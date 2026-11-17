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
 * \file    parent_list.php
 * \ingroup school
 * \brief   Parents: the Chamilo users that are Human Resources Managers (ROLE_HR). Read-only, Chamilo is the source.
 */

require_once __DIR__.'/lib/school_bootstrap.inc.php';
require_once __DIR__.'/class/chamiloclient.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

schoolStartPage();
$self = $_SERVER['PHP_SELF'].'?mainmenu=school&leftmenu=schoolparents';
if (GETPOST('action', 'aZ09') === 'importchamilo') {
	schoolRunPeopleImport('parents');
	header('Location: '.$self);
	exit;
}
$self = $_SERVER['PHP_SELF'].'?mainmenu=school&leftmenu=schoolparents';
if (GETPOST('action', 'aZ09') === 'importchamilo') {
	schoolRunPeopleImport('parents');
	header('Location: '.$self);
	exit;
}

llxHeader('', $langs->trans('SchoolParents'));
print load_fiche_titre($langs->trans('SchoolParents'), '', 'fa-user-friends');
print schoolPeopleImportButton($self);
print '<span class="opacitymedium">'.$langs->trans('SchoolParentsListHelp').'</span><br><br>';

$client = schoolGetClient();
if ($client === null) {
	print '<div class="warning">'.$langs->trans('SchoolNotConfigured').'</div>';
	llxFooter();
	$db->close();
	exit;
}

// /api/users has no filter on the status, but exposes the roles: read the pages and keep ROLE_HR (status 4).
$parents = array();
$error = '';
$maxPages = 100;
for ($page = 1; $page <= $maxPages; $page++) {
	$res = $client->request('GET', '/api/users', array('page' => $page, 'itemsPerPage' => 100));
	if (!$res['ok']) {
		$error = $res['error'];
		break;
	}
	$rows = ChamiloClient::members($res['data']);
	foreach ($rows as $u) {
		if (is_array($u) && isset($u['id']) && in_array('ROLE_HR', (array) ($u['roles'] ?? array()), true) && (int) ($u['active'] ?? 1) !== -2) {
			$parents[] = $u;
		}
	}
	if (count($rows) < 100) {
		break;
	}
}
if ($error !== '') {
	print '<div class="error">'.dol_escape_htmltag($error).'</div>';
}
usort($parents, static function (array $a, array $b): int {
	return strcasecmp(($a['lastname'] ?? '').' '.($a['firstname'] ?? ''), ($b['lastname'] ?? '').' '.($b['firstname'] ?? ''));
});

$pg = schoolPageParams();
$total = count($parents);
$pg['page'] = min($pg['page'], max(1, (int) ceil($total / $pg['limit'])));
$pgQuery = array('mainmenu' => 'school', 'leftmenu' => 'schoolparents');
$shown = array_slice($parents, ($pg['page'] - 1) * $pg['limit'], $pg['limit']);
print schoolPager($_SERVER['PHP_SELF'], $pgQuery, $total, $pg['limit'], $pg['page']);
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Login').'</td><td>'.$langs->trans('Name').'</td><td>'.$langs->trans('Email').'</td><td>'.$langs->trans('Status').'</td></tr>';
foreach ($shown as $u) {
	$active = (int) ($u['active'] ?? 1) === 1;
	print '<tr class="oddeven"><td>'.img_picto('', 'user', 'class="pictofixedwidth"').dol_escape_htmltag((string) ($u['username'] ?? '')).' <span class="opacitymedium">#'.((int) $u['id']).'</span></td>';
	print '<td>'.dol_escape_htmltag(trim(($u['firstname'] ?? '').' '.($u['lastname'] ?? ''))).'</td>';
	print '<td>'.dol_escape_htmltag((string) ($u['email'] ?? '')).'</td>';
	print '<td>'.($active ? $langs->trans('Enabled') : '<span class="opacitymedium">'.$langs->trans('Disabled').'</span>').'</td></tr>';
}
if (!$parents && $error === '') {
	print '<tr class="oddeven"><td colspan="4" class="opacitymedium">'.$langs->trans('SchoolNoParent').'</td></tr>';
}
print '</table>';
print schoolPager($_SERVER['PHP_SELF'], $pgQuery, $total, $pg['limit'], $pg['page']);

llxFooter();
$db->close();
