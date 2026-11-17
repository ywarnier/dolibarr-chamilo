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
require_once __DIR__.'/schoolstudent.class.php';

/**
 * Create a parent from Dolibarr. A parent is a contact of a third party (the customer who pays); in Chamilo it becomes
 * a human resources manager who follows the children. Nothing is duplicated: a contact, or else a third party, that has
 * the same email is reused. The Chamilo account is created at the next synchronization.
 */
class SchoolParent
{
	/** @var DoliDB */
	private $db;
	/** @var User */
	private $user;

	/**
	 * @param DoliDB $db   Database handler
	 * @param User   $user Current user
	 */
	public function __construct($db, $user)
	{
		$this->db = $db;
		$this->user = $user;
	}

	/**
	 * @param string    $firstname  First name
	 * @param string    $lastname   Last name
	 * @param string    $email      Email, required: the Chamilo account is created from it
	 * @param string    $phone      Phone, may be empty
	 * @param list<int> $studentIds Students who are the children of this parent
	 * @param string    $relation   parent, guardian or other
	 * @param bool      $isPayer    Whether the parent pays for the children (the shares are chosen at invoicing)
	 * @return array{contact:int,soc:int,reused:bool,error:string} error is a language key, or a database message
	 */
	public function create(string $firstname, string $lastname, string $email, string $phone, array $studentIds, string $relation, bool $isPayer): array
	{
		global $conf;
		$P = MAIN_DB_PREFIX;
		$entity = (int) $conf->entity;
		$fail = static function (string $error): array {
			return array('contact' => 0, 'soc' => 0, 'reused' => false, 'error' => $error);
		};
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';

		$firstname = trim($firstname);
		$lastname = trim($lastname);
		$email = trim($email);
		$phone = trim($phone);
		if ($lastname === '') {
			return $fail('SchoolErrParentName');
		}
		if ($email === '' || !isValidEmail($email)) {
			return $fail('SchoolErrParentEmail');
		}

		$lower = $this->db->escape(dol_strtolower($email));
		$contacts = $this->ids("SELECT rowid FROM ".$P."socpeople WHERE entity IN (".getEntity('contact').") AND fk_soc > 0 AND LOWER(email) = '".$lower."'");
		if (count($contacts) > 1) {
			return $fail('SchoolErrParentAmbiguous');
		}
		$reused = false;
		if ($contacts) {
			$contactId = $contacts[0];
			$socid = (int) $this->one("SELECT fk_soc FROM ".$P."socpeople WHERE rowid = ".$contactId);
			$reused = true;
		} else {
			$socs = $this->ids("SELECT rowid FROM ".$P."societe WHERE entity IN (".getEntity('societe').") AND LOWER(email) = '".$lower."'");
			if (count($socs) > 1) {
				return $fail('SchoolErrParentAmbiguous');
			}
			if ($socs) {
				$socid = $socs[0];
				$reused = true;
			} else {
				$soc = new Societe($this->db);
				$soc->name = trim($firstname.' '.$lastname);
				$soc->email = $email;
				$soc->phone = $phone;
				$soc->client = 1;
				$soc->particulier = 1;
				$soc->code_client = -1;
				$soc->status = 1;
				$socid = (int) $soc->create($this->user);
				if ($socid <= 0) {
					return $fail($soc->error !== '' ? $soc->error : implode(', ', $soc->errors));
				}
			}
			$contact = new Contact($this->db);
			$contact->socid = $socid;
			$contact->firstname = $firstname;
			$contact->lastname = $lastname;
			$contact->email = $email;
			$contact->phone_pro = $phone;
			$contact->statut = 1;
			$contactId = (int) $contact->create($this->user);
			if ($contactId <= 0) {
				return $fail($contact->error !== '' ? $contact->error : implode(', ', $contact->errors));
			}
		}

		// The Chamilo account of the parent: queued once, until it exists.
		$g = $this->db->query("SELECT rowid, chamilo_user_id FROM ".$P."chamilo_guardian WHERE entity = ".$entity." AND fk_socpeople = ".$contactId);
		$row = $g ? $this->db->fetch_object($g) : null;
		if ($row) {
			$guardianId = (int) $row->rowid;
			$needsAccount = (int) $row->chamilo_user_id <= 0;
		} else {
			if (!$this->db->query("INSERT INTO ".$P."chamilo_guardian (entity, fk_socpeople, sync_status, datec) VALUES (".$entity.", ".$contactId.", 0, '".$this->db->idate(dol_now())."')")) {
				return $fail($this->db->lasterror());
			}
			$guardianId = (int) $this->db->last_insert_id($P.'chamilo_guardian');
			$needsAccount = true;
		}
		if ($needsAccount) {
			(new SyncQueue($this->db))->enqueue('guardian', $guardianId, 'create');
		}

		// The children: they follow through this parent in Chamilo. A child already linked keeps its link as it is.
		$students = new SchoolStudent($this->db);
		foreach (array_unique(array_map('intval', $studentIds)) as $sid) {
			if ($sid <= 0 || $this->one("SELECT rowid FROM ".$P."chamilo_student WHERE entity = ".$entity." AND rowid = ".$sid) <= 0) {
				continue;
			}
			$err = $students->addParent($sid, $socid, $contactId, $relation, $isPayer, 0.0, true);
			if ($err !== '' && $err !== 'SchoolErrParentAlreadyLinked') {
				return array('contact' => $contactId, 'soc' => $socid, 'reused' => $reused, 'error' => $err);
			}
		}
		return array('contact' => $contactId, 'soc' => $socid, 'reused' => $reused, 'error' => '');
	}

	/**
	 * @param string $sql Query that selects ids
	 * @return list<int>
	 */
	private function ids(string $sql): array
	{
		$out = array();
		$r = $this->db->query($sql);
		while ($r && ($o = $this->db->fetch_row($r))) {
			$out[] = (int) $o[0];
		}
		return $out;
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
