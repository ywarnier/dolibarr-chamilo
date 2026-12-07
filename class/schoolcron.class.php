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

/**
 * \file    class/schoolcron.class.php
 * \ingroup chamilo
 * \brief   Scheduled job that drains the Chamilo sync queue.
 */

require_once __DIR__.'/../lib/school.lib.php';
require_once __DIR__.'/syncqueue.class.php';
require_once __DIR__.'/schoolcoursesync.class.php';
require_once __DIR__.'/schoolsessionsync.class.php';
require_once __DIR__.'/schoolteachersync.class.php';
require_once __DIR__.'/schoolstudentsync.class.php';
require_once __DIR__.'/schoolclasssync.class.php';
require_once __DIR__.'/schoolroomsync.class.php';
require_once __DIR__.'/schoolschedulesync.class.php';
require_once __DIR__.'/schoolattendancepull.class.php';
require_once __DIR__.'/schoolstats.class.php';

/**
 * Cron entry points. Dolibarr instantiates the class with $db, calls the method and reads $output and $error.
 */
class SchoolCron
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $output = '';
	/** @var string */
	public $error = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Push due jobs to Chamilo.
	 *
	 * @param int $maxJobs Jobs per run
	 * @return int 0 if OK, <0 if the run could not start
	 */
	public function runSync($maxJobs = 50): int
	{
		$client = schoolGetClient();
		if ($client === null) {
			$this->output = 'School sync skipped: Chamilo URL or API key not set';
			return 0;
		}

		// Only an administrator's key can send changes to Chamilo. The role is read again once a day; when it cannot be read
		// (Chamilo unreachable) the synchronization goes on and each job reports its own error.
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		$role = getDolGlobalString('SCHOOL_CHAMILO_KEY_ROLE');
		if ($role === '' || dol_now() - getDolGlobalInt('SCHOOL_CHAMILO_KEY_ROLE_AT') > 86400) {
			$who = $client->keyRole();
			if ($who['role'] !== '') {
				$role = $who['role'];
				dolibarr_set_const($this->db, 'SCHOOL_CHAMILO_KEY_ROLE', $role, 'chaine', 0, '', (int) $GLOBALS['conf']->entity);
				dolibarr_set_const($this->db, 'SCHOOL_CHAMILO_KEY_ROLE_AT', (string) dol_now(), 'chaine', 0, '', (int) $GLOBALS['conf']->entity);
			}
		}
		if ($role !== '' && $role !== 'admin') {
			(new SchoolStats($this->db))->snapshot();
			$this->output = 'School sync skipped: the Chamilo key belongs to '.($role === 'session_manager' ? 'a session manager, who can only read' : 'an account that is not an administrator').'; an administrator key is needed to send changes';
			return 0;
		}

		$queue = new SyncQueue($this->db);
		$queue->releaseStuck();
		$queue->purgeDone(getDolGlobalInt('SCHOOL_LOG_KEEP_DAYS', 30));

		$done = 0;
		$retried = 0;
		$failed = 0;
		foreach ($queue->claimDue((int) $maxJobs) as $job) {
			$result = $this->dispatch($client, $job);
			if ($result['ok']) {
				$queue->markDone($job['id'], $result['hash']);
				$done++;
			} elseif ($queue->markFailed($job['id'], $job['attempts'], $result['error'], $result['retryable'])) {
				$retried++;
			} else {
				$failed++;
			}
		}

		$this->output = 'School sync: '.$done.' done, '.$retried.' to retry, '.$failed.' failed';

		// What Chamilo recorded comes back after what Dolibarr sends, so a new date is not read before it exists.
		$pull = (new SchoolAttendancePull($this->db))->run($client);
		(new SchoolStats($this->db))->snapshot();
		$this->output .= '; attendance: '.$pull['updated'].' of '.$pull['checked'].' dates read'.($pull['errors'] ? ', '.count($pull['errors']).' not readable' : '');
		return 0;
	}

	/**
	 * Run one job. Handlers for each object type are added with their phase; an unknown type fails for good
	 * so it shows in the log instead of looping.
	 *
	 * @param ChamiloClient       $client Client
	 * @param array<string,mixed> $job    Job from SyncQueue::claimDue
	 * @return array{ok:bool,error:string,retryable:bool,hash:string}
	 */
	private function dispatch(ChamiloClient $client, array $job): array
	{
		global $user;
		if ($job['type'] === 'course' && in_array($job['action'], array('create', 'update'), true)) {
			return (new SchoolCourseSync($this->db, $user))->push($client, (int) $job['object_id']);
		}
		if ($job['type'] === 'session' && in_array($job['action'], array('create', 'update'), true)) {
			return (new SchoolSessionSync($this->db, $user))->push($client, (int) $job['object_id']);
		}
		if ($job['type'] === 'teacher' && in_array($job['action'], array('create', 'update'), true)) {
			return (new SchoolTeacherSync($this->db))->push($client, (int) $job['object_id']);
		}
		if ($job['type'] === 'student' && in_array($job['action'], array('create', 'update'), true)) {
			return (new SchoolStudentSync($this->db))->push($client, (int) $job['object_id']);
		}
		if ($job['type'] === 'guardian' && in_array($job['action'], array('create', 'update'), true)) {
			return (new SchoolStudentSync($this->db))->pushGuardian($client, (int) $job['object_id']);
		}
		if ($job['type'] === 'enrolment' && in_array($job['action'], array('create', 'update', 'delete'), true)) {
			return (new SchoolStudentSync($this->db))->pushEnrolment($client, (int) $job['object_id']);
		}
		if ($job['type'] === 'class' && in_array($job['action'], array('create', 'update'), true)) {
			return (new SchoolClassSync($this->db))->push($client, (int) $job['object_id']);
		}
		if ($job['type'] === 'branch' && in_array($job['action'], array('create', 'update'), true)) {
			return (new SchoolBranchSync($this->db))->push($client, (int) $job['object_id']);
		}
		if ($job['type'] === 'room' && in_array($job['action'], array('create', 'update'), true)) {
			return (new SchoolRoomSync($this->db))->push($client, (int) $job['object_id']);
		}
		if ($job['type'] === 'occurrence' && in_array($job['action'], array('create', 'update', 'delete'), true)) {
			return (new SchoolScheduleSync($this->db))->push($client, (int) $job['object_id']);
		}
		if ($job['type'] === 'course_teachers' || $job['type'] === 'session_teachers') {
			return (new SchoolTeacherSync($this->db))->pushAssignments($client, $job['type'] === 'course_teachers' ? 'course' : 'session', (int) $job['object_id']);
		}
		return array('ok' => false, 'error' => 'No handler for '.$job['type'].'/'.$job['action'], 'retryable' => false, 'hash' => '');
	}
}
