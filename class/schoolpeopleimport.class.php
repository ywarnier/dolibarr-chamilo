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
require_once __DIR__.'/syncqueue.class.php';
require_once __DIR__.'/schoolstudent.class.php';
require_once __DIR__.'/schoolstudentsync.class.php';

/**
 * Import the students, teachers and parents that exist in Chamilo into Dolibarr. Safe to repeat, and it never
 * duplicates: a Chamilo user already linked is skipped, one that matches an existing Dolibarr record (same email, or for
 * a student the same unique name) is linked to it, and only the others are created. An ambiguous match is not guessed:
 * it is reported and left alone. Nothing is written to Chamilo except a queued update that stamps the Dolibarr reference.
 *
 * Report: array{created:int,linked:int,skipped:int,errors:list<string>}.
 */
class SchoolPeopleImport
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
	 * @param ChamiloClient $client Client
	 * @return array{created:int,linked:int,skipped:int,errors:list<string>}
	 */
	public function importStudents(ChamiloClient $client): array
	{
		global $conf;
		$P = MAIN_DB_PREFIX;
		$entity = (int) $conf->entity;
		$rep = $this->report();
		$users = $this->chamiloUsers($client, 'ROLE_STUDENT', array('ROLE_ADMIN', 'ROLE_TEACHER', 'ROLE_HR'), $rep);
		foreach ($users as $u) {
			$cid = (int) $u['id'];
			if ($this->scalar("SELECT rowid FROM ".$P."chamilo_student WHERE entity = ".$entity." AND chamilo_user_id = ".$cid) > 0) {
				$rep['skipped']++;
				continue;
			}
			$first = trim((string) ($u['firstname'] ?? ''));
			$last = trim((string) ($u['lastname'] ?? ''));
			$email = trim((string) ($u['email'] ?? ''));
			$username = (string) ($u['username'] ?? '');
			$active = (int) ($u['active'] ?? 1) === 1 ? 1 : 0;

			// Same email, else same name when it is unambiguous, among the students not linked to Chamilo yet.
			$free = "SELECT rowid FROM ".$P."chamilo_student WHERE entity = ".$entity." AND chamilo_user_id IS NULL AND ";
			$ids = array();
			if ($email !== '') {
				$ids = $this->column($free."LOWER(email) = '".$this->db->escape(dol_strtolower($email))."'");
			}
			if (!$ids && $first !== '' && $last !== '') {
				$ids = $this->column($free."LOWER(firstname) = '".$this->db->escape(dol_strtolower($first))."' AND LOWER(lastname) = '".$this->db->escape(dol_strtolower($last))."'");
			}
			if (count($ids) > 1) {
				$rep['errors'][] = $username.': '.count($ids).' students of Dolibarr match this Chamilo user, link it by hand';
				continue;
			}
			if ($ids) {
				$id = $ids[0];
				$this->db->query("UPDATE ".$P."chamilo_student SET chamilo_user_id = ".$cid.", chamilo_username = '".$this->db->escape($username)."' WHERE rowid = ".$id);
				$rep['linked']++;
			} else {
				if ($first === '' || $last === '') {
					$rep['errors'][] = $username.': the Chamilo user has no first or last name';
					continue;
				}
				if ($email !== '' && !isValidEmail($email)) {
					$email = '';
				}
				$sql = "INSERT INTO ".$P."chamilo_student (entity, ref, firstname, lastname, email, chamilo_user_id, chamilo_username, status, sync_status, datec, fk_user_creat) VALUES ("
					.$entity.", '".$this->db->escape('tmp'.uniqid())."', '".$this->db->escape($first)."', '".$this->db->escape($last)."', ".($email === '' ? 'NULL' : "'".$this->db->escape($email)."'").", "
					.$cid.", '".$this->db->escape($username)."', ".$active.", 0, '".$this->db->idate(dol_now())."', ".((int) $this->user->id).")";
				if (!$this->db->query($sql)) {
					$rep['errors'][] = $username.': '.$this->db->lasterror();
					continue;
				}
				$id = (int) $this->db->last_insert_id($P.'chamilo_student');
				$this->db->query("UPDATE ".$P."chamilo_student SET ref = 'STU".str_pad((string) $id, 5, '0', STR_PAD_LEFT)."' WHERE rowid = ".$id);
				$rep['created']++;
			}
			// Stamps the Dolibarr reference on the Chamilo account (an update: the account is not created again).
			(new SyncQueue($this->db))->enqueue('student', $id, 'update');
		}
		return $rep;
	}

	/**
	 * @param ChamiloClient $client Client
	 * @return array{created:int,linked:int,skipped:int,errors:list<string>}
	 */
	public function importTeachers(ChamiloClient $client): array
	{
		global $conf;
		$P = MAIN_DB_PREFIX;
		$entity = (int) $conf->entity;
		require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
		$rep = $this->report();
		$users = $this->chamiloUsers($client, 'ROLE_TEACHER', array('ROLE_ADMIN', 'ROLE_GLOBAL_ADMIN'), $rep);
		foreach ($users as $u) {
			$cid = (int) $u['id'];
			if ($this->scalar("SELECT rowid FROM ".$P."chamilo_teacher WHERE entity = ".$entity." AND chamilo_user_id = ".$cid) > 0) {
				$rep['skipped']++;
				continue;
			}
			$first = trim((string) ($u['firstname'] ?? ''));
			$last = trim((string) ($u['lastname'] ?? ''));
			$email = trim((string) ($u['email'] ?? ''));
			$username = (string) ($u['username'] ?? '');
			if ($email === '' || !isValidEmail($email)) {
				$rep['errors'][] = $username.': the Chamilo user has no valid email, which is needed to find the Dolibarr user';
				continue;
			}

			$found = $this->db->query("SELECT rowid, employee, login FROM ".$P."user WHERE entity IN (".getEntity('user').") AND LOWER(email) = '".$this->db->escape(dol_strtolower($email))."'");
			$rows = array();
			while ($found && ($o = $this->db->fetch_object($found))) {
				$rows[] = $o;
			}
			if (count($rows) > 1) {
				$rep['errors'][] = $username.': several Dolibarr users have the email '.$email.', link it by hand';
				continue;
			}
			if ($rows) {
				if ((int) $rows[0]->employee !== 1) {
					$rep['errors'][] = $username.': the Dolibarr user '.$rows[0]->login.' has this email but is not flagged as an employee, flag it and import again';
					continue;
				}
				$userId = (int) $rows[0]->rowid;
				$link = true;
			} else {
				$login = $this->freeLogin($username !== '' ? $username : dol_string_nospecial(dol_strtolower($first.'.'.$last)));
				$new = new User($this->db);
				$new->login = $login;
				$new->firstname = $first;
				$new->lastname = $last !== '' ? $last : $login;
				$new->email = $email;
				$new->employee = 1;
				$new->admin = 0;
				// No password and disabled: the teacher exists for the school, and cannot log in to Dolibarr.
				$new->statut = 0;
				$userId = $new->create($this->user);
				if ($userId <= 0) {
					$rep['errors'][] = $username.': '.$new->error;
					continue;
				}
				$link = false;
			}

			$existing = $this->scalar("SELECT rowid FROM ".$P."chamilo_teacher WHERE entity = ".$entity." AND fk_user = ".$userId);
			if ($existing > 0) {
				// This user is a teacher with another Chamilo account (or none yet): do not replace it silently.
				$hasAccount = $this->scalar("SELECT rowid FROM ".$P."chamilo_teacher WHERE rowid = ".$existing." AND chamilo_user_id IS NOT NULL");
				if ($hasAccount > 0) {
					$rep['errors'][] = $username.': the Dolibarr teacher with this email is linked to another Chamilo account already';
					continue;
				}
				$this->db->query("UPDATE ".$P."chamilo_teacher SET chamilo_user_id = ".$cid.", chamilo_username = '".$this->db->escape($username)."' WHERE rowid = ".$existing);
				$tid = $existing;
			} else {
				$sql = "INSERT INTO ".$P."chamilo_teacher (entity, fk_user, chamilo_user_id, chamilo_username, sync_status, datec, fk_user_creat) VALUES ("
					.$entity.", ".$userId.", ".$cid.", '".$this->db->escape($username)."', 0, '".$this->db->idate(dol_now())."', ".((int) $this->user->id).")";
				if (!$this->db->query($sql)) {
					$rep['errors'][] = $username.': '.$this->db->lasterror();
					continue;
				}
				$tid = (int) $this->db->last_insert_id($P.'chamilo_teacher');
			}
			$rep[$link ? 'linked' : 'created']++;
			(new SyncQueue($this->db))->enqueue('teacher', $tid, 'update');
		}
		return $rep;
	}

	/**
	 * Parents are the Chamilo human resources managers. A parent is a contact of a third party in Dolibarr: the contact
	 * and third party are found by email and created only when missing. The children each follows in Chamilo are linked
	 * to the students already imported.
	 *
	 * @param ChamiloClient $client Client
	 * @return array{created:int,linked:int,skipped:int,errors:list<string>}
	 */
	public function importParents(ChamiloClient $client): array
	{
		global $conf;
		$P = MAIN_DB_PREFIX;
		$entity = (int) $conf->entity;
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
		$rep = $this->report();
		$users = $this->chamiloUsers($client, 'ROLE_HR', array('ROLE_ADMIN', 'ROLE_GLOBAL_ADMIN'), $rep);
		foreach ($users as $u) {
			$cid = (int) $u['id'];
			$first = trim((string) ($u['firstname'] ?? ''));
			$last = trim((string) ($u['lastname'] ?? ''));
			$email = trim((string) ($u['email'] ?? ''));
			$username = (string) ($u['username'] ?? '');

			$contactId = (int) $this->scalar("SELECT fk_socpeople FROM ".$P."chamilo_guardian WHERE entity = ".$entity." AND chamilo_user_id = ".$cid);
			if ($contactId > 0) {
				$rep['skipped']++;
			} else {
				if ($email === '' || !isValidEmail($email)) {
					$rep['errors'][] = $username.': the Chamilo user has no valid email, which is needed to find the Dolibarr contact';
					continue;
				}
				$lower = $this->db->escape(dol_strtolower($email));
				$contacts = $this->column("SELECT rowid FROM ".$P."socpeople WHERE entity IN (".getEntity('contact').") AND fk_soc > 0 AND LOWER(email) = '".$lower."'");
				if (count($contacts) > 1) {
					$rep['errors'][] = $username.': several Dolibarr contacts have the email '.$email.', link it by hand';
					continue;
				}
				$created = false;
				if ($contacts) {
					$contactId = $contacts[0];
					$socid = (int) $this->scalar("SELECT fk_soc FROM ".$P."socpeople WHERE rowid = ".$contactId);
				} else {
					$socs = $this->column("SELECT rowid FROM ".$P."societe WHERE entity IN (".getEntity('societe').") AND LOWER(email) = '".$lower."'");
					if (count($socs) > 1) {
						$rep['errors'][] = $username.': several Dolibarr third parties have the email '.$email.', link it by hand';
						continue;
					}
					if ($socs) {
						$socid = $socs[0];
					} else {
						$soc = new Societe($this->db);
						$soc->name = trim($first.' '.$last) !== '' ? trim($first.' '.$last) : $username;
						$soc->email = $email;
						$soc->client = 1;
						$soc->particulier = 1;
						$soc->code_client = -1;
						$soc->status = 1;
						$socid = (int) $soc->create($this->user);
						if ($socid <= 0) {
							$rep['errors'][] = $username.': '.$soc->error;
							continue;
						}
					}
					$contact = new Contact($this->db);
					$contact->socid = $socid;
					$contact->firstname = $first;
					$contact->lastname = $last !== '' ? $last : $username;
					$contact->email = $email;
					$contact->statut = 1;
					$contactId = (int) $contact->create($this->user);
					if ($contactId <= 0) {
						$rep['errors'][] = $username.': '.$contact->error;
						continue;
					}
					$created = true;
				}
				$gid = (int) $this->scalar("SELECT rowid FROM ".$P."chamilo_guardian WHERE entity = ".$entity." AND fk_socpeople = ".$contactId);
				if ($gid > 0) {
					$this->db->query("UPDATE ".$P."chamilo_guardian SET chamilo_user_id = ".$cid.", chamilo_username = '".$this->db->escape($username)."', sync_status = 1 WHERE rowid = ".$gid);
				} else {
					$sql = "INSERT INTO ".$P."chamilo_guardian (entity, fk_socpeople, chamilo_user_id, chamilo_username, sync_status, datec) VALUES ("
						.$entity.", ".$contactId.", ".$cid.", '".$this->db->escape($username)."', 1, '".$this->db->idate(dol_now())."')";
					if (!$this->db->query($sql)) {
						$rep['errors'][] = $username.': '.$this->db->lasterror();
						continue;
					}
				}
				$rep[$created ? 'created' : 'linked']++;
			}

			$socid = (int) $this->scalar("SELECT fk_soc FROM ".$P."socpeople WHERE rowid = ".$contactId);
			if ($socid > 0) {
				$this->linkChildren($client, $cid, $socid, $contactId, $rep);
			}
		}
		return $rep;
	}

	/**
	 * Link the students that Chamilo says the parent follows. A link that exists already is kept as it is.
	 *
	 * @param ChamiloClient       $client    Client
	 * @param int                 $parentCid Chamilo id of the parent
	 * @param int                 $socid     Third party id
	 * @param int                 $contactId Contact id
	 * @param array<string,mixed> $rep       Report, for the errors
	 */
	private function linkChildren(ChamiloClient $client, int $parentCid, int $socid, int $contactId, array &$rep): void
	{
		global $conf;
		$P = MAIN_DB_PREFIX;
		$res = $client->request('GET', '/api/user_rel_users', array('friend' => '/api/users/'.$parentCid, 'relationType' => SchoolStudentSync::RELATION_FOLLOWS, 'itemsPerPage' => 200));
		if (!$res['ok']) {
			$rep['errors'][] = 'Children of the Chamilo parent #'.$parentCid.': '.$res['error'];
			return;
		}
		foreach (ChamiloClient::members($res['data']) as $rel) {
			$iri = is_array($rel['user'] ?? null) ? (string) ($rel['user']['@id'] ?? '') : (string) ($rel['user'] ?? '');
			$sid = schoolIriId($iri);
			if ($sid === null) {
				continue;
			}
			$student = (int) $this->scalar("SELECT rowid FROM ".$P."chamilo_student WHERE entity = ".((int) $conf->entity)." AND chamilo_user_id = ".$sid);
			if ($student <= 0) {
				continue; // the child is not imported (yet)
			}
			$link = (int) $this->scalar("SELECT rowid FROM ".$P."chamilo_student_parent WHERE fk_student = ".$student." AND fk_soc = ".$socid);
			if ($link > 0) {
				continue;
			}
			$err = (new SchoolStudent($this->db))->addParent($student, $socid, $contactId, 'parent', false, 0.0, true);
			if ($err !== '') {
				$rep['errors'][] = 'Link the parent #'.$parentCid.' to the student #'.$student.': '.$err;
			}
		}
	}

	/**
	 * @return array{created:int,linked:int,skipped:int,errors:list<string>}
	 */
	private function report(): array
	{
		return array('created' => 0, 'linked' => 0, 'skipped' => 0, 'errors' => array());
	}

	/**
	 * The Chamilo users with a role, and none of the excluded roles; deleted accounts and the service account (1) left out.
	 *
	 * @param ChamiloClient       $client  Client
	 * @param string              $role    Role to keep
	 * @param list<string>        $exclude Roles that rule a user out
	 * @param array<string,mixed> $rep     Report, for a read error
	 * @return list<array<string,mixed>>
	 */
	private function chamiloUsers(ChamiloClient $client, string $role, array $exclude, array &$rep): array
	{
		$out = array();
		for ($page = 1; $page <= 100; $page++) {
			$res = $client->request('GET', '/api/users', array('page' => $page, 'itemsPerPage' => 100));
			if (!$res['ok']) {
				$rep['errors'][] = 'Read the Chamilo users: '.$res['error'];
				break;
			}
			$rows = ChamiloClient::members($res['data']);
			foreach ($rows as $u) {
				if (!is_array($u) || (int) ($u['id'] ?? 0) <= 1 || (int) ($u['active'] ?? 1) === -2) {
					continue;
				}
				$roles = (array) ($u['roles'] ?? array());
				if (in_array($role, $roles, true) && !array_intersect($exclude, $roles)) {
					$out[] = $u;
				}
			}
			if (count($rows) < 100) {
				break;
			}
		}
		return $out;
	}

	/**
	 * @param string $base Wanted login
	 * @return string A login that no Dolibarr user has
	 */
	private function freeLogin(string $base): string
	{
		$login = $base;
		for ($i = 2; $this->scalar("SELECT rowid FROM ".MAIN_DB_PREFIX."user WHERE login = '".$this->db->escape($login)."'") > 0; $i++) {
			$login = $base.$i;
		}
		return $login;
	}

	/**
	 * @param string $sql Query that selects one id
	 * @return int The id, 0 when no row
	 */
	private function scalar(string $sql): int
	{
		$r = $this->db->query($sql);
		$o = $r ? $this->db->fetch_row($r) : null;
		return $o ? (int) $o[0] : 0;
	}

	/**
	 * @param string $sql Query that selects ids
	 * @return list<int>
	 */
	private function column(string $sql): array
	{
		$out = array();
		$r = $this->db->query($sql);
		while ($r && ($o = $this->db->fetch_row($r))) {
			$out[] = (int) $o[0];
		}
		return $out;
	}
}
