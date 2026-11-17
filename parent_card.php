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
 * \file    parent_card.php
 * \ingroup chamilo
 * \brief   Create a parent (a contact of a third party) and choose its children; the Chamilo account follows at the sync.
 */

require_once __DIR__.'/lib/school_bootstrap.inc.php';
require_once __DIR__.'/class/schoolparent.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

schoolStartPage();
schoolRequireRight('write');
if (!$user->hasRight('societe', 'creer') || !$user->hasRight('societe', 'contact', 'creer')) {
	accessforbidden();
}

$P = MAIN_DB_PREFIX;
$entity = (int) $conf->entity;
$studentId = GETPOSTINT('studentid');
$listUrl = dol_buildpath('/chamilo/parent_list.php', 1).'?mainmenu=chamilo&leftmenu=schoolparents';
$studentUrl = static function (int $id): string {
	return dol_buildpath('/chamilo/student_card.php', 1).'?id='.$id.'&mainmenu=chamilo&leftmenu=schoolstudents';
};
$backUrl = $studentId > 0 ? $studentUrl($studentId) : $listUrl;

if (GETPOST('action', 'aZ09') === 'add') {
	$ids = array_map('intval', GETPOST('student_ids', 'array:int'));
	$res = (new SchoolParent($db, $user))->create(
		GETPOST('firstname', 'alphanohtml'),
		GETPOST('lastname', 'alphanohtml'),
		GETPOST('email', 'alphanohtml'),
		GETPOST('phone', 'alphanohtml'),
		$ids,
		GETPOST('relation', 'aZ09'),
		GETPOSTINT('payer') > 0
	);
	if ($res['error'] === '') {
		setEventMessages($langs->trans($res['reused'] ? 'SchoolParentReused' : 'SchoolParentCreated'), null);
		header('Location: '.$backUrl);
		exit;
	}
	setEventMessages(strpos($res['error'], 'School') === 0 ? $langs->trans($res['error']) : $res['error'], null, 'errors');
}

// Students that can be chosen as children, searchable by name or reference.
$options = array();
$q = $db->query("SELECT rowid, ref, firstname, lastname FROM {$P}chamilo_student WHERE entity = {$entity} AND status = 1 ORDER BY lastname, firstname");
while ($q && ($o = $db->fetch_object($q))) {
	$options[(int) $o->rowid] = $o->ref.' '.$o->firstname.' '.$o->lastname;
}
$chosen = GETPOSTISSET('student_ids') ? array_map('intval', GETPOST('student_ids', 'array:int')) : ($studentId > 0 ? array($studentId) : array());

llxHeader('', $langs->trans('SchoolNewParent'));
print load_fiche_titre($langs->trans('SchoolNewParent'), '<a href="'.dol_escape_htmltag($backUrl).'">'.$langs->trans('BackToList').'</a>', 'fa-user-friends');
print '<div class="opacitymedium">'.$langs->trans('SchoolNewParentHelp').'</div><br>';

print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="add">';
if ($studentId > 0) {
	print '<input type="hidden" name="studentid" value="'.$studentId.'">';
}
print '<table class="border centpercent">';
print '<tr><td class="titlefieldcreate">'.$langs->trans('Firstname').'</td><td><input type="text" name="firstname" value="'.dol_escape_htmltag(GETPOST('firstname', 'alphanohtml')).'"></td></tr>';
print '<tr><td class="fieldrequired">'.$langs->trans('Lastname').'</td><td><input type="text" name="lastname" value="'.dol_escape_htmltag(GETPOST('lastname', 'alphanohtml')).'" required></td></tr>';
print '<tr><td class="fieldrequired">'.$langs->trans('Email').'</td><td><input type="email" class="minwidth300" name="email" value="'.dol_escape_htmltag(GETPOST('email', 'alphanohtml')).'" required> <span class="opacitymedium">'.$langs->trans('SchoolParentEmailHelp').'</span></td></tr>';
print '<tr><td>'.$langs->trans('Phone').'</td><td><input type="text" name="phone" value="'.dol_escape_htmltag(GETPOST('phone', 'alphanohtml')).'"></td></tr>';
print '<tr><td>'.$langs->trans('SchoolRelation').'</td><td><select name="relation">';
foreach (array('parent' => 'SchoolRelParent', 'guardian' => 'SchoolRelGuardian', 'other' => 'SchoolRelOther') as $k => $label) {
	print '<option value="'.$k.'"'.(GETPOST('relation', 'aZ09') === $k ? ' selected' : '').'>'.$langs->trans($label).'</option>';
}
print '</select></td></tr>';
print '<tr><td>'.$langs->trans('SchoolPayer').'</td><td><input type="checkbox" name="payer" value="1"'.(GETPOSTINT('payer') > 0 ? ' checked' : '').'> <span class="opacitymedium">'.$langs->trans('SchoolParentPayerHelp').'</span></td></tr>';
print '<tr><td>'.$langs->trans('SchoolChildren').'</td><td>';
if (!$options) {
	print '<span class="opacitymedium">'.$langs->trans('SchoolNoStudentYet').'</span>';
} else {
	print Form::multiselectarray('student_ids', $options, $chosen, 0, 0, 'minwidth500 maxwidth100p', 0, 0, '', '', $langs->trans('SchoolSearchStudents'));
}
print '</td></tr></table>';
print '<div class="center"><input type="submit" class="button button-save" value="'.dol_escape_htmltag($langs->trans('Create')).'"> <a class="button button-cancel" href="'.dol_escape_htmltag($backUrl).'">'.$langs->trans('Cancel').'</a></div></form>';

llxFooter();
$db->close();
