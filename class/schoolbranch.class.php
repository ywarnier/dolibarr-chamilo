<?php
/* Copyright (C) 2026 School contributors
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

require_once __DIR__.'/syncqueue.class.php';
require_once __DIR__.'/chamiloclient.class.php';
require_once __DIR__.'/../lib/schoollogic.lib.php';

/**
 * A branch is a site of the school (a campus, a building). It is the parent of the rooms, in Dolibarr as in Chamilo
 * where it is a Branch. It is created in either system and kept in step: Dolibarr sends its changes, and the import
 * brings in the branches Chamilo has. The module never deletes a branch in Chamilo.
 */
class SchoolBranch
{
	/** @var DoliDB */
	private $db;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * @param string $label       Name of the branch
	 * @param string $description Description, may be empty
	 * @param string $adminName   Person in charge, may be empty
	 * @param string $adminEmail  Email of the person in charge, may be empty
	 * @param string $adminPhone  Phone of the person in charge, may be empty
	 * @return array{id:int,error:string} error is a language key or a database message
	 */
	public function create(string $label, string $description, string $adminName, string $adminEmail, string $adminPhone): array
	{
		global $conf;
		$check = $this->check($label, $adminEmail, $adminPhone, 0);
		if ($check !== '') {
			return array('id' => 0, 'error' => $check);
		}
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."chamilo_branch (entity, label, description, admin_name, admin_email, admin_phone, sync_status, datec) VALUES ("
			.((int) $conf->entity).", '".$this->db->escape(trim($label))."', ".$this->text($description).", ".$this->text($adminName).", ".$this->text($adminEmail).", ".$this->text($adminPhone).", 0, '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			return array('id' => 0, 'error' => $this->db->lasterror());
		}
		$id = (int) $this->db->last_insert_id(MAIN_DB_PREFIX.'chamilo_branch');
		(new SyncQueue($this->db))->enqueue('branch', $id, 'update');
		return array('id' => $id, 'error' => '');
	}

	/**
	 * @param int    $id          School branch id
	 * @param string $label       Name of the branch
	 * @param string $description Description
	 * @param string $adminName   Person in charge
	 * @param string $adminEmail  Email of the person in charge
	 * @param string $adminPhone  Phone of the person in charge
	 * @return string '' when saved, else a language key or a database message
	 */
	public function update(int $id, string $label, string $description, string $adminName, string $adminEmail, string $adminPhone): string
	{
		if ($this->one("SELECT rowid FROM ".MAIN_DB_PREFIX."chamilo_branch WHERE rowid = ".$id) <= 0) {
			return 'SchoolErrNotFound';
		}
		$check = $this->check($label, $adminEmail, $adminPhone, $id);
		if ($check !== '') {
			return $check;
		}
		$sql = "UPDATE ".MAIN_DB_PREFIX."chamilo_branch SET label = '".$this->db->escape(trim($label))."', description = ".$this->text($description).", admin_name = ".$this->text($adminName)
			.", admin_email = ".$this->text($adminEmail).", admin_phone = ".$this->text($adminPhone)." WHERE rowid = ".$id;
		if (!$this->db->query($sql)) {
			return $this->db->lasterror();
		}
		(new SyncQueue($this->db))->enqueue('branch', $id, 'update');
		return '';
	}

	/**
	 * Remove a branch of Dolibarr. Refused while a room is in it. Chamilo keeps its branch.
	 *
	 * @param int $id School branch id
	 * @return string '' when removed, else a language key or a database message
	 */
	public function delete(int $id): string
	{
		if ($this->one("SELECT rowid FROM ".MAIN_DB_PREFIX."chamilo_room WHERE fk_branch = ".$id." LIMIT 1") > 0) {
			return 'SchoolErrBranchHasRooms';
		}
		if (!$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."chamilo_branch WHERE rowid = ".$id)) {
			return $this->db->lasterror();
		}
		return '';
	}

	/**
	 * Bring in the branches Chamilo has. One that is known by its Chamilo id is skipped; one of Dolibarr with the same
	 * name is linked, not duplicated; the others are created. Nothing is changed in Chamilo.
	 *
	 * @param ChamiloClient $client Client
	 * @return array{created:int,linked:int,known:int,errors:list<string>}
	 */
	public function importFromChamilo(ChamiloClient $client): array
	{
		$report = array('created' => 0, 'linked' => 0, 'known' => 0, 'errors' => array());
		$res = $client->request('GET', '/api/branches', array('itemsPerPage' => 200));
		if (!$res['ok']) {
			$report['errors'][] = $res['error'];
			return $report;
		}
		foreach (ChamiloClient::members($res['data']) as $b) {
			if (!is_array($b) || empty($b['id'])) {
				continue;
			}
			$r = $this->adopt($b);
			if ($r['error'] !== '') {
				$report['errors'][] = trim((string) ($b['title'] ?? '#'.$b['id'])).': '.$r['error'];
			} else {
				$report[$r['state']]++;
			}
		}
		return $report;
	}

	/**
	 * The Dolibarr branch that is this Chamilo branch, created when there is none. Used by the import of the rooms too.
	 *
	 * @param array<string,mixed> $b A branch as Chamilo returns it (id, title)
	 * @return array{id:int,state:string,error:string} state is known, linked or created
	 */
	public function adopt(array $b): array
	{
		global $conf;
		$P = MAIN_DB_PREFIX;
		$entity = (int) $conf->entity;
		$chamiloId = (int) $b['id'];
		$title = trim((string) ($b['title'] ?? ''));
		$known = $this->one("SELECT rowid FROM ".$P."chamilo_branch WHERE entity = ".$entity." AND chamilo_branch_id = ".$chamiloId);
		if ($known > 0) {
			return array('id' => $known, 'state' => 'known', 'error' => '');
		}
		if ($title === '') {
			$title = 'Branch '.$chamiloId;
		}
		$same = $this->one("SELECT rowid FROM ".$P."chamilo_branch WHERE entity = ".$entity." AND LOWER(label) = '".$this->db->escape(dol_strtolower($title))."'");
		if ($same > 0) {
			if ($this->one("SELECT rowid FROM ".$P."chamilo_branch WHERE rowid = ".$same." AND chamilo_branch_id IS NOT NULL") > 0) {
				return array('id' => 0, 'state' => '', 'error' => 'a branch of Dolibarr with this name is linked to another branch of Chamilo');
			}
			// The Dolibarr data is kept; the change is sent to Chamilo at the next synchronization.
			$this->db->query("UPDATE ".$P."chamilo_branch SET chamilo_branch_id = ".$chamiloId." WHERE rowid = ".$same);
			(new SyncQueue($this->db))->enqueue('branch', $same, 'update');
			return array('id' => $same, 'state' => 'linked', 'error' => '');
		}
		$sql = "INSERT INTO ".$P."chamilo_branch (entity, label, description, chamilo_branch_id, sync_status, last_sync, datec) VALUES ("
			.$entity.", '".$this->db->escape(dol_substr($title, 0, 250))."', ".$this->text((string) ($b['description'] ?? '')).", ".$chamiloId.", 1, '".$this->db->idate(dol_now())."', '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			return array('id' => 0, 'state' => '', 'error' => $this->db->lasterror());
		}
		return array('id' => (int) $this->db->last_insert_id($P.'chamilo_branch'), 'state' => 'created', 'error' => '');
	}

	/**
	 * @param string $label      Name
	 * @param string $adminEmail Email, may be empty
	 * @param string $adminPhone Phone, may be empty
	 * @param int    $exceptId   Branch being edited, 0 for a new one
	 * @return string '' when valid, else a language key
	 */
	private function check(string $label, string $adminEmail, string $adminPhone, int $exceptId): string
	{
		global $conf;
		$label = trim($label);
		if ($label === '' || dol_strlen($label) > 250) {
			return 'SchoolErrBranchName';
		}
		if (trim($adminEmail) !== '' && !isValidEmail(trim($adminEmail))) {
			return 'ErrorBadEMail';
		}
		// Chamilo accepts digits, spaces and + - ( ) . only.
		if (trim($adminPhone) !== '' && !preg_match('/^[\d\s+\-().]{1,40}$/', trim($adminPhone))) {
			return 'SchoolErrBranchPhone';
		}
		if ($this->one("SELECT rowid FROM ".MAIN_DB_PREFIX."chamilo_branch WHERE entity = ".((int) $conf->entity)." AND LOWER(label) = '".$this->db->escape(dol_strtolower($label))."' AND rowid <> ".$exceptId) > 0) {
			return 'SchoolErrBranchExists';
		}
		return '';
	}

	/**
	 * @param string $value Text
	 * @return string SQL literal, NULL when empty
	 */
	private function text(string $value): string
	{
		$value = trim($value);
		return $value === '' ? 'NULL' : "'".$this->db->escape($value)."'";
	}

	/**
	 * @param string $sql Query that selects one value
	 * @return int The value, 0 when no row
	 */
	private function one(string $sql): int
	{
		$r = $this->db->query($sql);
		$o = $r ? $this->db->fetch_row($r) : null;
		return $o ? (int) $o[0] : 0;
	}
}
