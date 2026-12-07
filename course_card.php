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
 * \file    course_card.php
 * \ingroup chamilo
 * \brief   Create a course in Dolibarr, or edit its label, price and visibility; it is then sent to Chamilo by the sync queue.
 */

require_once __DIR__.'/lib/school_bootstrap.inc.php';
require_once __DIR__.'/class/schoolcoursesync.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

schoolStartPage();
schoolRequireRight('write');

$P = MAIN_DB_PREFIX;
$id = GETPOSTINT('id');
$listUrl = dol_buildpath('/chamilo/course_list.php', 1).'?mainmenu=chamilo&leftmenu=schoolcourses';

// The course being edited: its product (label, price) and what Chamilo gave back.
$course = null;
if ($id > 0) {
	$resql = $db->query("SELECT c.*, p.ref, p.label, p.price, p.rowid AS pid FROM {$P}chamilo_course AS c INNER JOIN {$P}product AS p ON p.rowid = c.fk_product WHERE c.rowid = ".$id." AND c.entity = ".((int) $conf->entity));
	$course = $resql ? $db->fetch_object($resql) : null;
	if (!$course) {
		accessforbidden();
	}
}

$errors = array();
$sync = new SchoolCourseSync($db, $user);
if (GETPOST('action', 'aZ09') === 'save') {
	$input = schoolCheckCourseInput(GETPOST('title', 'alphanohtml'), GETPOST('price', 'alphanohtml'), GETPOST('visibility', 'alphanohtml'), $course === null);
	foreach ($input['errors'] as $key) {
		$errors[] = $langs->trans($key);
	}
	if (!$errors) {
		if ($course === null) {
			$res = $sync->createLocal(array('title' => $input['title'], 'price' => $input['price'], 'visibility' => (int) $input['visibility']));
			$ok = $res['error'] === '';
			$message = 'SchoolCourseQueued';
			$error = $res['error'];
		} else {
			$res = $sync->updateLocal($id, array('title' => $input['title'], 'price' => $input['price'], 'visibility' => $input['visibility']));
			$ok = $res['error'] === '';
			$message = $res['changed'] ? 'SchoolCourseSaved' : 'SchoolCourseNoChange';
			$error = $res['error'];
		}
		if ($ok) {
			setEventMessages($langs->trans($message), null);
			header('Location: '.$listUrl);
			exit;
		}
		$errors[] = $langs->trans($error) !== $error ? $langs->trans($error) : $error;
	}
	setEventMessages('', $errors, 'errors');
}

// Values shown: what was typed when the form came back with an error, else what the course has.
$posted = GETPOST('action', 'aZ09') === 'save';
$title = $posted ? GETPOST('title', 'alphanohtml') : ($course ? (string) $course->label : '');
$price = $posted ? GETPOST('price', 'alphanohtml') : ($course && (float) $course->price > 0 ? (string) price2num((float) $course->price) : '');
$visibility = $posted ? GETPOST('visibility', 'alphanohtml') : ($course ? ($course->visibility === null ? '' : (string) $course->visibility) : '1');

$heading = $course ? $langs->trans('SchoolEditCourse') : $langs->trans('SchoolNewCourse');
llxHeader('', $heading, '', '', 0, 0, '', array(SCHOOL_CSS));
print load_fiche_titre($heading, '<a href="'.dol_escape_htmltag($listUrl).'">'.$langs->trans('BackToList').'</a>', 'fa-book');
print schoolHelp($langs->trans($course ? 'SchoolCourseEditHelp' : 'SchoolCourseCreateHelp'));

print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="save">';
if ($course) {
	print '<input type="hidden" name="id" value="'.$id.'">';
}
print '<table class="border centpercent">';
print '<tr><td class="titlefieldcreate fieldrequired">'.$langs->trans('Label').'</td><td><input type="text" class="minwidth400" name="title" maxlength="250" value="'.dol_escape_htmltag($title).'" required></td></tr>';
print '<tr><td>'.$langs->trans('SchoolPriceHT').'</td><td><input type="text" class="width100" name="price" value="'.dol_escape_htmltag($price).'"> '.schoolHelp($langs->trans('SchoolCoursePriceHelp'), 'span').'</td></tr>';
print '<tr><td'.($course && $course->visibility === null ? '' : ' class="fieldrequired"').'>'.$langs->trans('SchoolVisibility').'</td><td><select name="visibility">';
if ($course && $course->visibility === null) {
	print '<option value=""'.($visibility === '' ? ' selected' : '').'>'.$langs->trans('SchoolVisibilityKeep').'</option>';
}
foreach (schoolCourseVisibilities() as $v) {
	print '<option value="'.$v.'"'.($visibility === (string) $v ? ' selected' : '').'>'.$langs->trans('SchoolVisibility'.$v).'</option>';
}
print '</select> '.schoolHelp($langs->trans('SchoolCourseVisibilityHelp'), 'span', true).'</td></tr>';
if ($course) {
	print '<tr><td>'.$langs->trans('Ref').'</td><td><a href="'.DOL_URL_ROOT.'/product/card.php?id='.((int) $course->pid).'">'.img_picto('', 'service', 'class="pictofixedwidth"').dol_escape_htmltag($course->ref).'</a></td></tr>';
	print '<tr><td>'.$langs->trans('SchoolChamiloCode').'</td><td>'.($course->chamilo_id ? dol_escape_htmltag((string) $course->code).' <span class="opacitymedium">#'.((int) $course->chamilo_id).'</span>' : '<span class="opacitymedium">'.$langs->trans('SchoolCourseNotSentYet').'</span>').' '.schoolHelp($langs->trans('SchoolCourseCodeHelp'), 'span').'</td></tr>';
	print '<tr><td>'.$langs->trans('SchoolLanguage').'</td><td>'.dol_escape_htmltag((string) $course->language).'</td></tr>';
	$st = (int) $course->sync_status;
	print '<tr><td>'.$langs->trans('SchoolSyncStatus').'</td><td>'.($st === 1 ? $langs->trans('SchoolStatusSynced') : ($st === 2 ? '<span class="error">'.$langs->trans('SchoolStatusError').'</span> '.dol_escape_htmltag((string) $course->last_error) : $langs->trans('SchoolStatusPending'))).'</td></tr>';
}
print '</table>';
print '<div class="center"><input type="submit" class="button button-save" value="'.dol_escape_htmltag($langs->trans($course ? 'Save' : 'Create')).'"> ';
print '<a class="button button-cancel" href="'.dol_escape_htmltag($listUrl).'">'.$langs->trans('Cancel').'</a></div>';
print '</form>';

schoolHelpToggle();

llxFooter();
$db->close();
