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
 * \file    branch_list.php
 * \ingroup chamilo
 * \brief   Branches (sites of the school): the parent of the rooms, mirrored as branches in Chamilo.
 */

require_once __DIR__.'/lib/school_bootstrap.inc.php';
require_once __DIR__.'/class/schoolbranch.class.php';
require_once __DIR__.'/class/schoolcron.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

schoolStartPage();

$P = MAIN_DB_PREFIX;
$entity = (int) $conf->entity;
$self = $_SERVER['PHP_SELF'].'?mainmenu=chamilo&leftmenu=schoolbranches';
$action = GETPOST('action', 'aZ09');
$branches = new SchoolBranch($db);
$canWrite = $user->hasRight('chamilo', 'write');
$say = static function (string $error) use ($langs): string {
	return (strpos($error, 'School') === 0 || $error === 'ErrorBadEMail') ? $langs->trans($error) : $error;
};
$fields = static function (): array {
	return array(GETPOST('label', 'alphanohtml'), GETPOST('description', 'alphanohtml'), GETPOST('admin_name', 'alphanohtml'), GETPOST('admin_email', 'alphanohtml'), GETPOST('admin_phone', 'alphanohtml'));
};

if (in_array($action, array('add', 'save', 'remove', 'import', 'syncnow'), true)) {
	schoolRequireRight($action === 'import' || $action === 'syncnow' ? 'sync' : 'write');
	if ($action === 'add') {
		$res = $branches->create(...$fields());
		setEventMessages($res['error'] === '' ? $langs->trans('SchoolQueued') : $say($res['error']), null, $res['error'] === '' ? 'mesgs' : 'errors');
	} elseif ($action === 'save') {
		$error = $branches->update(GETPOSTINT('branchid'), ...$fields());
		setEventMessages($error === '' ? $langs->trans('SchoolQueued') : $say($error), null, $error === '' ? 'mesgs' : 'errors');
	} elseif ($action === 'remove') {
		$error = $branches->delete(GETPOSTINT('branchid'));
		setEventMessages($error === '' ? $langs->trans('SchoolBranchRemoved') : $say($error), null, $error === '' ? 'mesgs' : 'errors');
	} elseif ($action === 'import') {
		$client = schoolGetClient();
		if ($client === null) {
			setEventMessages($langs->trans('SchoolNotConfigured'), null, 'errors');
		} else {
			$report = $branches->importFromChamilo($client);
			setEventMessages($langs->trans('SchoolBranchesImported', $report['created'], $report['linked'], $report['known']), $report['errors'] ?: null, $report['errors'] ? 'warnings' : 'mesgs');
		}
	} else {
		$cron = new SchoolCron($db);
		$cron->runSync();
		setEventMessages($cron->output, null);
	}
	header('Location: '.$self);
	exit;
}

llxHeader('', $langs->trans('SchoolBranches'), '', '', 0, 0, '', array(SCHOOL_CSS));
print load_fiche_titre($langs->trans('SchoolBranches'), '', 'fa-building');
print schoolHelp($langs->trans('SchoolBranchesHelp'));

$post = static function (string $act, string $label, string $class = 'button') use ($self): string {
	return '<form method="POST" action="'.dol_escape_htmltag($self).'" class="inline-block"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="'.$act.'"><input type="submit" class="'.$class.'" value="'.dol_escape_htmltag($label).'"></form> ';
};
if ($user->hasRight('chamilo', 'sync')) {
	print $post('import', $langs->trans('SchoolImportFromChamilo')).$post('syncnow', $langs->trans('SchoolSyncNow'));
	print '<br><br>';
}

$sql = "SELECT b.*, (SELECT COUNT(*) FROM {$P}chamilo_room AS r WHERE r.fk_branch = b.rowid) AS nbrooms FROM {$P}chamilo_branch AS b WHERE b.entity = {$entity} ORDER BY b.label";
$resql = $db->query($sql);
$cols = 8;
print '<table class="noborder centpercent"><tr class="liste_titre"><td>'.$langs->trans('Label').'</td><td>'.$langs->trans('Description').'</td><td>'.$langs->trans('SchoolBranchAdminName').'</td><td>'.$langs->trans('Email').'</td><td>'.$langs->trans('Phone').'</td><td class="right">'.$langs->trans('SchoolRooms').'</td><td>'.$langs->trans('SchoolSyncStatus').'</td><td></td></tr>';
$nb = 0;
while ($resql && ($o = $db->fetch_object($resql))) {
	$nb++;
	$fid = 'branchform'.((int) $o->rowid);
	print '<tr class="oddeven">';
	if ($canWrite) {
		print '<td><input type="text" name="label" form="'.$fid.'" value="'.dol_escape_htmltag($o->label).'" required></td><td><input type="text" class="minwidth200" name="description" form="'.$fid.'" value="'.dol_escape_htmltag((string) $o->description).'"></td>';
		print '<td><input type="text" name="admin_name" form="'.$fid.'" value="'.dol_escape_htmltag((string) $o->admin_name).'"></td><td><input type="text" name="admin_email" form="'.$fid.'" value="'.dol_escape_htmltag((string) $o->admin_email).'"></td><td><input type="text" class="width100" name="admin_phone" form="'.$fid.'" value="'.dol_escape_htmltag((string) $o->admin_phone).'"></td>';
	} else {
		print '<td>'.dol_escape_htmltag($o->label).'</td><td>'.dol_escape_htmltag((string) $o->description).'</td><td>'.dol_escape_htmltag((string) $o->admin_name).'</td><td>'.dol_escape_htmltag((string) $o->admin_email).'</td><td>'.dol_escape_htmltag((string) $o->admin_phone).'</td>';
	}
	print '<td class="right"><a href="'.dol_buildpath('/chamilo/room_list.php', 1).'?mainmenu=chamilo&leftmenu=schoolrooms&branch='.((int) $o->rowid).'">'.((int) $o->nbrooms).'</a></td><td>';
	if ((int) $o->sync_status === 1) {
		print $langs->trans('SchoolStatusSynced').($o->chamilo_branch_id ? ' <span class="opacitymedium">#'.((int) $o->chamilo_branch_id).'</span>' : '');
	} elseif ((int) $o->sync_status === 2) {
		print '<span class="error" title="'.dol_escape_htmltag((string) $o->last_error).'">'.$langs->trans('SchoolStatusError').'</span>';
	} else {
		print $langs->trans('SchoolStatusPending');
	}
	print '</td><td class="right nowraponall">';
	if ($canWrite) {
		print '<form id="'.$fid.'" method="POST" action="'.dol_escape_htmltag($self).'" class="inline-block"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="save"><input type="hidden" name="branchid" value="'.((int) $o->rowid).'"><input type="submit" class="button smallpaddingimp" value="'.dol_escape_htmltag($langs->trans('Save')).'"></form> ';
		if ((int) $o->nbrooms === 0) {
			print '<form method="POST" action="'.dol_escape_htmltag($self).'" class="inline-block"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="remove"><input type="hidden" name="branchid" value="'.((int) $o->rowid).'"><input type="submit" class="button smallpaddingimp" value="'.dol_escape_htmltag($langs->trans('Delete')).'" onclick="return confirm(\''.dol_escape_js($langs->trans('SchoolBranchRemoveConfirm')).'\');"></form>';
		}
	}
	print '</td></tr>';
}
if ($nb === 0) {
	print '<tr class="oddeven"><td colspan="'.$cols.'" class="opacitymedium">'.$langs->trans('SchoolNoBranchYet').'</td></tr>';
}
print '</table>';

if ($canWrite) {
	print '<br>'.load_fiche_titre($langs->trans('SchoolNewBranch'), '', '');
	print '<form method="POST" action="'.dol_escape_htmltag($self).'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="add"><table class="border centpercent">';
	print '<tr><td class="titlefieldcreate fieldrequired">'.$langs->trans('Label').'</td><td><input type="text" name="label" class="minwidth300" required></td></tr>';
	print '<tr><td>'.$langs->trans('Description').'</td><td><input type="text" name="description" class="minwidth400"></td></tr>';
	print '<tr><td>'.$langs->trans('SchoolBranchAdminName').'</td><td><input type="text" name="admin_name"></td></tr>';
	print '<tr><td>'.$langs->trans('Email').'</td><td><input type="text" name="admin_email" class="minwidth300"></td></tr>';
	print '<tr><td>'.$langs->trans('Phone').'</td><td><input type="text" name="admin_phone"></td></tr></table>';
	print '<div class="center"><input type="submit" class="button button-save" value="'.dol_escape_htmltag($langs->trans('Create')).'"></div></form>';
}

schoolHelpToggle();

llxFooter();
$db->close();
