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
 * \file    index.php
 * \ingroup chamilo
 * \brief   Home: the figures of the school and their evolution, then the sync queue.
 */

require_once __DIR__.'/lib/school_bootstrap.inc.php';
require_once __DIR__.'/class/syncqueue.class.php';
require_once __DIR__.'/class/schoolstats.class.php';

/**
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

schoolStartPage();

llxHeader('', $langs->trans('School'), '', '', 0, 0, '', array(SCHOOL_CSS));
print load_fiche_titre($langs->trans('School'), '', 'fa-graduation-cap');
print schoolHelp($langs->trans('SchoolHomeHelp'));

if (schoolGetClient() === null) {
	$msg = $langs->trans('SchoolNotConfigured');
	if ($user->hasRight('chamilo', 'setup')) {
		$msg .= ' <a href="'.dol_buildpath('/chamilo/admin/setup.php', 1).'">'.$langs->trans('SchoolSetup').'</a>';
	}
	print '<div class="warning">'.$msg.'</div>';
}

// ---- Figures. Reading them also records the current month, which feeds the evolution charts.
$stats = new SchoolStats($db);
$now = $stats->snapshot();
$history = $stats->history(12);

$tile = static function (string $labelKey, int $value, string $url = '', string $hintKey = '') use ($langs): string {
	$num = $url !== '' ? '<a href="'.dol_escape_htmltag($url).'">'.$value.'</a>' : (string) $value;
	return '<div class="schooltile"'.($hintKey !== '' ? ' title="'.dol_escape_htmltag($langs->trans($hintKey)).'"' : '').'><div class="schooltile-value">'.$num.'</div><div class="schooltile-label">'.$langs->trans($labelKey).'</div></div>';
};
$page = static function (string $file, string $menu) {
	return dol_buildpath('/chamilo/'.$file, 1).'?mainmenu=chamilo&leftmenu='.$menu;
};
print '<style>
.schooltiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin:0 0 14px}
.schooltile{border:1px solid rgba(128,128,128,.3);border-radius:6px;padding:10px 12px}
.schooltile-value{font-size:1.9em;font-weight:600;line-height:1.1}
.schooltile-label{opacity:.75;margin-top:3px}
.schoolcharts{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:18px;margin:6px 0 18px}
.schoolchart-title{font-weight:600;margin-bottom:4px}
</style>';
print '<div class="schooltiles">';
print $tile('SchoolStatActiveStudents', $now['active_students'], $page('student_list.php', 'schoolstudents'));
print $tile('SchoolStatActiveTeachers', $now['active_teachers'], $page('teacher_list.php', 'schoolteachers'));
print $tile('SchoolStatActiveParents', $now['active_parents'], $page('parent_list.php', 'schoolparents'));
print $tile('SchoolStatCourses', $now['courses'], $page('course_list.php', 'schoolcourses'));
print $tile('SchoolStatSessions', $now['sessions'], $page('session_list.php', 'schoolsessions'));
print '</div><div class="schooltiles">';
print $tile('SchoolStatRunningSessions', $now['running_sessions'], $page('session_list.php', 'schoolsessions'), 'SchoolStatRunningSessionsHint');
print $tile('SchoolStatClasses', $now['classes'], $page('class_list.php', 'schoolclasses'));
print $tile('SchoolStatEnrolments', $now['enrolments']);
print $tile('SchoolStatUpcomingDates', $now['upcoming_dates'], isModEnabled('resource') ? $page('schedule.php', 'schoolschedule') : '');
print '</div>';

$series = static function (string $field) use ($history): array {
	return array_map(static function (array $h) use ($field): array {
		return array('month' => $h['month'], 'value' => $h[$field]);
	}, $history);
};
print '<div class="schoolcharts">';
print schoolBarChart($langs->trans('SchoolChartStudents'), $series('active_students'));
print schoolBarChart($langs->trans('SchoolChartSessions'), $series('running_sessions'));
print '</div>';
print schoolHelp($langs->trans('SchoolStatsHelp'));

// ---- Synchronization queue
$counts = (new SyncQueue($db))->countByStatus();
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">'.$langs->trans('SchoolSyncQueue').'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('SchoolQueuePending').'</td><td class="right">'.$counts[SyncQueue::PENDING].'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('SchoolQueueRunning').'</td><td class="right">'.$counts[SyncQueue::RUNNING].'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('SchoolQueueFailed').'</td><td class="right'.($counts[SyncQueue::FAILED] > 0 ? ' error' : '').'">'.$counts[SyncQueue::FAILED].'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('SchoolQueueDone').'</td><td class="right">'.$counts[SyncQueue::DONE].'</td></tr>';
print '</table>';
print '<div class="opacitymedium" style="margin-top:6px">'.$langs->trans('SchoolSyncQueueHelp', getDolGlobalInt('SCHOOL_LOG_KEEP_DAYS', 30)).'</div>';
print '<br><a href="'.dol_buildpath('/chamilo/sync_log.php', 1).'?mainmenu=chamilo&leftmenu=schoolsynclog">'.$langs->trans('SchoolSyncLog').'</a>';

schoolHelpToggle();

llxFooter();
$db->close();
