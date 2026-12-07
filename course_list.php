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
 * \file    course_list.php
 * \ingroup chamilo
 * \brief   Courses (Chamilo courses as service products), creation and edition, and import from Chamilo.
 */

require_once __DIR__.'/lib/school_bootstrap.inc.php';
require_once __DIR__.'/class/schoolcatalog.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

schoolStartPage();

if (GETPOST('action', 'aZ09') === 'import') {
	schoolRequireRight('sync');
	$client = schoolGetClient();
	if ($client === null) {
		setEventMessages($langs->trans('SchoolNotConfigured'), null, 'errors');
	} else {
		$report = (new SchoolCatalog($db, $user))->importAll($client);
		setEventMessages($langs->trans('SchoolImportCourses', $report['courses']['created'], $report['courses']['linked'], $report['courses']['updated']), null);
		setEventMessages($langs->trans('SchoolImportSessions', $report['sessions']['created'], $report['sessions']['linked'], $report['sessions']['updated']), null);
		if ($report['errors']) {
			setEventMessages($langs->trans('SchoolImportErrors', count($report['errors'])), array_slice($report['errors'], 0, 10), 'errors');
		}
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

llxHeader('', $langs->trans('SchoolCourses'), '', '', 0, 0, '', array(SCHOOL_CSS));
print load_fiche_titre($langs->trans('SchoolCourses'), '', 'fa-book');
print schoolHelp($langs->trans('SchoolCoursesHelp'));
print schoolHelp($langs->trans('SchoolCourseCreateHelp'));
if ($user->hasRight('chamilo', 'write')) {
	print '<a class="butAction" href="'.dol_buildpath('/chamilo/course_card.php', 1).'?mainmenu=chamilo&leftmenu=schoolcourses">'.$langs->trans('SchoolNewCourse').'</a> ';
}

if ($user->hasRight('chamilo', 'sync')) {
	print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" class="inline-block">';
	print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="import">';
	print '<input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('SchoolImportFromChamilo')).'">';
	print '</form> '.schoolHelp($langs->trans('SchoolImportHelp'), 'span').'<br><br>';
}

$sql = "SELECT c.rowid, c.code, c.language, c.chamilo_id, c.sync_status, c.last_error, c.last_sync, p.rowid AS pid, p.ref, p.label"
	." FROM ".MAIN_DB_PREFIX."chamilo_course AS c INNER JOIN ".MAIN_DB_PREFIX."product AS p ON p.rowid = c.fk_product"
	." WHERE c.entity = ".((int) $conf->entity)." ORDER BY p.label";
$resql = $db->query($sql);

// Teachers of each course, with their state (a row waiting to be removed no longer counts).
$teachers = array();
$tq = $db->query("SELECT ct.fk_course, ct.sync_status, u.firstname, u.lastname, u.login FROM ".MAIN_DB_PREFIX."chamilo_course_teacher AS ct INNER JOIN ".MAIN_DB_PREFIX."chamilo_teacher AS t ON t.rowid = ct.fk_teacher INNER JOIN ".MAIN_DB_PREFIX."user AS u ON u.rowid = t.fk_user WHERE ct.sync_status <> 3 ORDER BY u.lastname");
while ($tq && ($x = $db->fetch_object($tq))) {
	$teachers[(int) $x->fk_course][] = dol_escape_htmltag(trim($x->firstname.' '.$x->lastname) ?: $x->login).((int) $x->sync_status === 0 ? ' <span class="opacitymedium">('.$langs->trans('SchoolStatusPending').')</span>' : '');
}

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Ref').'</td><td>'.$langs->trans('Label').'</td><td>'.$langs->trans('SchoolLanguage').'</td><td>'.$langs->trans('SchoolTeachers').'</td><td>'.$langs->trans('SchoolChamiloId').'</td><td>'.$langs->trans('SchoolLastSync').'</td><td>'.$langs->trans('SchoolSyncStatus').'</td></tr>';
$nb = 0;
while ($resql && ($o = $db->fetch_object($resql))) {
	$nb++;
	$url = DOL_URL_ROOT.'/product/card.php?id='.((int) $o->pid);
	print '<tr class="oddeven"><td><a href="'.$url.'">'.img_picto('', 'service', 'class="pictofixedwidth"').dol_escape_htmltag($o->ref).'</a></td>';
	print '<td>'.dol_escape_htmltag($o->label);
	if ($user->hasRight('chamilo', 'write')) {
		print ' <a href="'.dol_buildpath('/chamilo/course_card.php', 1).'?id='.((int) $o->rowid).'&mainmenu=chamilo&leftmenu=schoolcourses" title="'.dol_escape_htmltag($langs->trans('Modify')).'">'.img_picto($langs->trans('Modify'), 'edit').'</a>';
	}
	print '</td><td>'.dol_escape_htmltag((string) $o->language).'</td>';
	print '<td>'.implode(', ', $teachers[(int) $o->rowid] ?? array());
	if ($user->hasRight('chamilo', 'teacher') && $o->chamilo_id) {
		print ' <a href="'.dol_buildpath('/chamilo/assign_teachers.php', 1).'?type=course&id='.((int) $o->rowid).'&mainmenu=chamilo">'.img_picto($langs->trans('SchoolAssign'), 'edit').'</a>';
		print ' <a href="'.dol_buildpath('/chamilo/schedule.php', 1).'?course='.((int) $o->rowid).'&mainmenu=chamilo&leftmenu=schoolschedule">'.img_picto($langs->trans('SchoolSchedule'), 'calendar').'</a>';
	}
	print '</td>';
	print '<td>'.($o->chamilo_id ? '#'.((int) $o->chamilo_id).' '.dol_escape_htmltag($o->code) : '').'</td>';
	print '<td>'.($o->last_sync ? dol_print_date($db->jdate($o->last_sync), 'dayhour') : '').'</td>';
	$st = (int) $o->sync_status;
	print '<td>'.($st === 1 ? $langs->trans('SchoolStatusSynced') : ($st === 2 ? '<span class="error" title="'.dol_escape_htmltag((string) $o->last_error).'">'.$langs->trans('SchoolStatusError').'</span>' : $langs->trans('SchoolStatusPending'))).'</td></tr>';
}
if ($nb === 0) {
	print '<tr class="oddeven"><td colspan="7" class="opacitymedium">'.$langs->trans('SchoolNothingYet').'</td></tr>';
}
print '</table>';

schoolHelpToggle();

llxFooter();
$db->close();
