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

require_once __DIR__.'/chamiloclient.class.php';
require_once __DIR__.'/../lib/schoollogic.lib.php';

/**
 * Creates or updates the branch of Chamilo that a branch of Dolibarr is. Safe to repeat. The module never deletes a
 * branch in Chamilo.
 */
class SchoolBranchSync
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
	 * @param ChamiloClient $client   Client
	 * @param int           $branchId School branch id
	 * @return array{ok:bool,error:string,retryable:bool,hash:string}
	 */
	public function push(ChamiloClient $client, int $branchId): array
	{
		$P = MAIN_DB_PREFIX;
		$fail = function (string $error, bool $retryable) use ($branchId, $P): array {
			$this->db->query("UPDATE ".$P."chamilo_branch SET sync_status = 2, last_error = '".$this->db->escape(dol_substr($error, 0, 2000))."' WHERE rowid = ".$branchId);
			return array('ok' => false, 'error' => $error, 'retryable' => $retryable, 'hash' => '');
		};
		$resql = $this->db->query("SELECT rowid, label, description, admin_name, admin_email, admin_phone, chamilo_branch_id FROM ".$P."chamilo_branch WHERE rowid = ".$branchId);
		$b = $resql ? $this->db->fetch_object($resql) : null;
		if (!$b) {
			return array('ok' => false, 'error' => 'Branch '.$branchId.' not found', 'retryable' => false, 'hash' => '');
		}
		// An empty field is sent as an empty string (Chamilo refuses null for a branch): clearing it in Dolibarr clears it in Chamilo.
		$blank = static function ($v): string {
			return trim((string) $v);
		};
		$payload = array('title' => trim((string) $b->label), 'description' => $blank($b->description), 'adminName' => $blank($b->admin_name), 'adminMail' => $blank($b->admin_email), 'adminPhone' => $blank($b->admin_phone));

		$chamiloId = (int) $b->chamilo_branch_id;
		if ($chamiloId <= 0) {
			$res = $client->request('POST', '/api/branches', array(), $payload);
			if (!$res['ok']) {
				return $fail('Create branch: '.$res['error'], $res['retryable']);
			}
			$chamiloId = (int) (is_array($res['data']) ? ($res['data']['id'] ?? schoolIriId((string) ($res['data']['@id'] ?? '')) ?? 0) : 0);
			if ($chamiloId <= 0) {
				return $fail('Create branch: Chamilo did not return an id', false);
			}
			$this->db->query("UPDATE ".$P."chamilo_branch SET chamilo_branch_id = ".$chamiloId." WHERE rowid = ".$branchId);
		} else {
			$res = $client->request('PATCH', '/api/branches/'.$chamiloId, array(), $payload);
			if (!$res['ok']) {
				return $fail($res['status'] === 404 ? 'The Chamilo branch no longer exists' : 'Update branch: '.$res['error'], $res['status'] !== 404 && $res['retryable']);
			}
		}
		$this->db->query("UPDATE ".$P."chamilo_branch SET sync_status = 1, last_sync = '".$this->db->idate(dol_now())."', last_error = NULL WHERE rowid = ".$branchId);
		return array('ok' => true, 'error' => '', 'retryable' => false, 'hash' => schoolPayloadHash($payload));
	}

	/**
	 * The Chamilo id of a branch, sending the branch first when Chamilo does not have it yet. A room needs it.
	 *
	 * @param ChamiloClient $client   Client
	 * @param int           $branchId School branch id
	 * @return int|string The Chamilo id, or the error message
	 */
	public function ensure(ChamiloClient $client, int $branchId)
	{
		$resql = $this->db->query("SELECT chamilo_branch_id FROM ".MAIN_DB_PREFIX."chamilo_branch WHERE rowid = ".$branchId);
		$b = $resql ? $this->db->fetch_object($resql) : null;
		if (!$b) {
			return 'The branch of the room does not exist';
		}
		if ((int) $b->chamilo_branch_id > 0) {
			return (int) $b->chamilo_branch_id;
		}
		$res = $this->push($client, $branchId);
		if (!$res['ok']) {
			return $res['error'];
		}
		$resql = $this->db->query("SELECT chamilo_branch_id FROM ".MAIN_DB_PREFIX."chamilo_branch WHERE rowid = ".$branchId);
		$b = $resql ? $this->db->fetch_object($resql) : null;
		return $b && (int) $b->chamilo_branch_id > 0 ? (int) $b->chamilo_branch_id : 'The branch could not be created in Chamilo';
	}
}
