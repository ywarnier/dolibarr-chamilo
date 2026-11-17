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
 * The figures of the Home page, and their history by month.
 *
 * Active students: students not marked inactive. Active teachers: teachers whose Dolibarr user is enabled. Active parents:
 * the parents that have, or wait for, a Chamilo account (a human resources manager) and whose contact is enabled. A session
 * is in progress in a month when its access dates (else its display dates) include a day of that month; a session
 * without a start date is not counted, one without an end date never ends.
 */
class SchoolStats
{
	/** Figures kept for each month. */
	public const FIELDS = array('active_students', 'active_teachers', 'active_parents', 'courses', 'sessions', 'running_sessions', 'enrolments', 'classes');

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
	 * @return array<string,int> The figures of today, by field name, plus upcoming_dates (the next 7 days)
	 */
	public function current(): array
	{
		global $conf;
		$P = MAIN_DB_PREFIX;
		$e = (int) $conf->entity;
		$today = date('Y-m-d', dol_now());
		return array(
			'active_students' => $this->count("SELECT COUNT(*) FROM {$P}chamilo_student WHERE entity = {$e} AND status = 1"),
			'active_teachers' => $this->count("SELECT COUNT(*) FROM {$P}chamilo_teacher AS t INNER JOIN {$P}user AS u ON u.rowid = t.fk_user WHERE t.entity = {$e} AND u.statut = 1"),
			'active_parents' => $this->count("SELECT COUNT(*) FROM {$P}chamilo_guardian AS g INNER JOIN {$P}socpeople AS c ON c.rowid = g.fk_socpeople WHERE g.entity = {$e} AND c.statut = 1"),
			'courses' => $this->count("SELECT COUNT(*) FROM {$P}chamilo_course WHERE entity = {$e}"),
			'sessions' => $this->count("SELECT COUNT(*) FROM {$P}chamilo_session WHERE entity = {$e}"),
			'running_sessions' => $this->runningSessions($today, $today),
			'enrolments' => $this->count("SELECT COUNT(*) FROM {$P}chamilo_enrolment WHERE entity = {$e} AND status = 1"),
			'classes' => $this->count("SELECT COUNT(*) FROM {$P}chamilo_class WHERE entity = {$e} AND status = 1"),
			'upcoming_dates' => $this->count("SELECT COUNT(*) FROM {$P}chamilo_occurrence WHERE entity = {$e} AND status = 0 AND date_start >= '".$this->db->idate(dol_now())."' AND date_start < '".$this->db->idate(dol_now() + 7 * 86400)."'"),
		);
	}

	/**
	 * Store the figures of the current month, and the number of sessions in progress of the months before the first row
	 * (known from the session dates). Cheap, safe to repeat.
	 *
	 * @return array<string,int> The current figures
	 */
	public function snapshot(): array
	{
		global $conf;
		$P = MAIN_DB_PREFIX;
		$e = (int) $conf->entity;
		$now = $this->current();
		$month = date('Y-m-01', dol_now());

		$cols = $vals = $upd = array();
		foreach (self::FIELDS as $f) {
			$cols[] = $f;
			$vals[] = (int) $now[$f];
			$upd[] = $f.' = VALUES('.$f.')';
		}
		$this->db->query("INSERT INTO {$P}chamilo_stat (entity, month, ".implode(', ', $cols).") VALUES ({$e}, '".$month."', ".implode(', ', $vals).") ON DUPLICATE KEY UPDATE ".implode(', ', $upd));

		// The months before our first row: sessions in progress come from their dates; the other figures are unknown.
		$first = $this->db->query("SELECT MIN(month) FROM {$P}chamilo_stat WHERE entity = {$e} AND active_students IS NOT NULL");
		$row = $first ? $this->db->fetch_row($first) : null;
		$firstMonth = $row && $row[0] ? (string) $row[0] : $month;
		for ($i = 1; $i <= 11; $i++) {
			$ts = strtotime('first day of -'.$i.' month 12:00:00', dol_now());
			$m = date('Y-m-01', $ts);
			if ($m >= $firstMonth) {
				continue;
			}
			$last = date('Y-m-t', $ts);
			$this->db->query("INSERT IGNORE INTO {$P}chamilo_stat (entity, month, running_sessions) VALUES ({$e}, '".$m."', ".$this->runningSessions($m, $last).")");
		}
		return $now;
	}

	/**
	 * @param int $months Number of months to return, ending with the current one
	 * @return list<array<string,mixed>> One entry per month, oldest first: month (YYYY-MM), then each field (null when unknown)
	 */
	public function history(int $months = 12): array
	{
		global $conf;
		$P = MAIN_DB_PREFIX;
		$known = array();
		$r = $this->db->query("SELECT * FROM {$P}chamilo_stat WHERE entity = ".((int) $conf->entity));
		while ($r && ($o = $this->db->fetch_object($r))) {
			$known[substr((string) $o->month, 0, 7)] = $o;
		}
		$out = array();
		for ($i = $months - 1; $i >= 0; $i--) {
			$key = date('Y-m', strtotime('first day of -'.$i.' month 12:00:00', dol_now()));
			$entry = array('month' => $key);
			foreach (self::FIELDS as $f) {
				$entry[$f] = isset($known[$key]) && $known[$key]->$f !== null ? (int) $known[$key]->$f : null;
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * Sessions whose dates include a day between two days.
	 *
	 * @param string $from First day, YYYY-MM-DD
	 * @param string $to   Last day, YYYY-MM-DD
	 * @return int
	 */
	private function runningSessions(string $from, string $to): int
	{
		global $conf;
		$P = MAIN_DB_PREFIX;
		$start = "COALESCE(access_start, display_start)";
		$end = "COALESCE(access_end, display_end)";
		return $this->count("SELECT COUNT(*) FROM {$P}chamilo_session WHERE entity = ".((int) $conf->entity)." AND ".$start." IS NOT NULL AND ".$start." < DATE_ADD('".$this->db->escape($to)."', INTERVAL 1 DAY) AND (".$end." IS NULL OR ".$end." >= '".$this->db->escape($from)."')");
	}

	/**
	 * @param string $sql Query that selects one number
	 * @return int
	 */
	private function count(string $sql): int
	{
		$r = $this->db->query($sql);
		$o = $r ? $this->db->fetch_row($r) : null;
		return $o ? (int) $o[0] : 0;
	}
}
