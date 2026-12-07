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
 * \ingroup chamilo
 * \brief   Parents: Dolibarr parents (contacts) with their children and sync state, and the Chamilo users that are Human Resources Managers (ROLE_HR).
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
$self = $_SERVER['PHP_SELF'].'?mainmenu=chamilo&leftmenu=schoolparents';
if (GETPOST('action', 'aZ09') === 'importchamilo') {
	schoolRunPeopleImport('parents');
	header('Location: '.$self);
	exit;
}

$P = MAIN_DB_PREFIX;
llxHeader('', $langs->trans('SchoolParents'), '', '', 0, 0, '', array(SCHOOL_CSS));
print load_fiche_titre($langs->trans('SchoolParents'), '', 'fa-user-friends');
if ($user->hasRight('chamilo', 'write') && $user->hasRight('societe', 'creer') && $user->hasRight('societe', 'contact', 'creer')) {
	print '<a class="butAction" href="'.dol_buildpath('/chamilo/parent_card.php', 1).'?action=create&mainmenu=chamilo&leftmenu=schoolparents">'.$langs->trans('SchoolNewParent').'</a> ';
}
print schoolPeopleImportButton($self);
print ''.schoolHelp($langs->trans('SchoolParentsListHelp'), 'span').'<br><br>';

// The Chamilo side. /api/users has no filter on the status but exposes the roles: read the pages and keep ROLE_HR (status 4).
$chamiloParents = array();
$error = '';
$client = schoolGetClient();
if ($client === null) {
	print '<div class="warning">'.$langs->trans('SchoolNotConfigured').'</div>';
} else {
	for ($page = 1; $page <= 100; $page++) {
		$res = $client->request('GET', '/api/users', array('page' => $page, 'itemsPerPage' => 100));
		if (!$res['ok']) {
			$error = $res['error'];
			break;
		}
		$members = ChamiloClient::members($res['data']);
		foreach ($members as $u) {
			if (is_array($u) && isset($u['id']) && in_array('ROLE_HR', (array) ($u['roles'] ?? array()), true) && (int) ($u['active'] ?? 1) !== -2) {
				$chamiloParents[] = $u;
			}
		}
		if (count($members) < 100) {
			break;
		}
	}
}
if ($error !== '') {
	print '<div class="error">'.dol_escape_htmltag($error).'</div>';
}

// The Dolibarr side: parents (contacts) that have, or are waiting for, a Chamilo account, with their children.
$mine = array();
$gq = $db->query("SELECT g.rowid, g.fk_socpeople, g.chamilo_user_id, g.chamilo_username, g.sync_status, g.last_error, c.firstname, c.lastname, c.email, c.fk_soc"
	." FROM ".$P."chamilo_guardian AS g INNER JOIN ".$P."socpeople AS c ON c.rowid = g.fk_socpeople WHERE g.entity = ".((int) $conf->entity));
while ($gq && ($g = $db->fetch_object($gq))) {
	$kids = array();
	$kq = $db->query("SELECT st.rowid, st.firstname, st.lastname FROM ".$P."chamilo_student_parent AS sp INNER JOIN ".$P."chamilo_student AS st ON st.rowid = sp.fk_student WHERE sp.fk_socpeople = ".((int) $g->fk_socpeople)." AND sp.chamilo_follow <> 2 ORDER BY st.lastname, st.firstname");
	while ($kq && ($k = $db->fetch_object($kq))) {
		$kids[] = '<a href="'.dol_buildpath('/chamilo/student_card.php', 1).'?id='.((int) $k->rowid).'&mainmenu=chamilo&leftmenu=schoolstudents">'.dol_escape_htmltag(trim($k->firstname.' '.$k->lastname)).'</a>';
	}
	$mine[] = array('g' => $g, 'kids' => $kids);
}

// One row per person: the Chamilo HR managers matched with their Dolibarr contact, then the Dolibarr parents not in Chamilo yet.
$list = array();
$shownInChamilo = array();
foreach ($chamiloParents as $u) {
	$m = null;
	foreach ($mine as $cand) {
		if ((int) $cand['g']->chamilo_user_id === (int) $u['id']) {
			$m = $cand;
			break;
		}
	}
	$shownInChamilo[(int) $u['id']] = true;
	$list[] = array(
		'login' => (string) ($u['username'] ?? ''), 'cid' => (int) $u['id'],
		'name' => trim(($u['firstname'] ?? '').' '.($u['lastname'] ?? '')), 'email' => (string) ($u['email'] ?? ''),
		'kids' => $m ? $m['kids'] : array(), 'dolibarr' => $m !== null, 'sync' => $m ? (int) $m['g']->sync_status : -1,
		'error' => $m ? (string) $m['g']->last_error : '', 'active' => (int) ($u['active'] ?? 1) === 1,
	);
}
foreach ($mine as $m) {
	if (isset($shownInChamilo[(int) $m['g']->chamilo_user_id])) {
		continue;
	}
	$list[] = array(
		'login' => (string) $m['g']->chamilo_username, 'cid' => (int) $m['g']->chamilo_user_id,
		'name' => trim($m['g']->firstname.' '.$m['g']->lastname), 'email' => (string) $m['g']->email,
		'kids' => $m['kids'], 'dolibarr' => true, 'sync' => (int) $m['g']->sync_status, 'error' => (string) $m['g']->last_error, 'active' => true,
	);
}
usort($list, static function (array $a, array $b): int {
	return strcasecmp($a['name'], $b['name']);
});

$pg = schoolPageParams();
$total = count($list);
$pg['page'] = min($pg['page'], max(1, (int) ceil($total / $pg['limit'])));
$pgQuery = array('mainmenu' => 'chamilo', 'leftmenu' => 'schoolparents');
$shown = array_slice($list, ($pg['page'] - 1) * $pg['limit'], $pg['limit']);
print schoolPager($_SERVER['PHP_SELF'], $pgQuery, $total, $pg['limit'], $pg['page']);
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Login').'</td><td>'.$langs->trans('Name').'</td><td>'.$langs->trans('Email').'</td><td>'.$langs->trans('SchoolChildren').'</td><td>'.$langs->trans('SchoolSyncStatus').'</td></tr>';
foreach ($shown as $r) {
	print '<tr class="oddeven"><td>'.img_picto('', 'user', 'class="pictofixedwidth"').dol_escape_htmltag($r['login']).($r['cid'] > 0 ? ' <span class="opacitymedium">#'.$r['cid'].'</span>' : '').'</td>';
	print '<td>'.dol_escape_htmltag($r['name']).($r['active'] ? '' : ' <span class="opacitymedium">('.$langs->trans('Disabled').')</span>').'</td>';
	print '<td>'.dol_escape_htmltag($r['email']).'</td><td>'.implode(', ', $r['kids']).'</td><td>';
	if (!$r['dolibarr']) {
		print '<span class="opacitymedium">'.$langs->trans('SchoolOnlyInChamilo').'</span>';
	} elseif ($r['sync'] === 1) {
		print $langs->trans('SchoolStatusSynced');
	} elseif ($r['sync'] === 2) {
		print '<span class="error" title="'.dol_escape_htmltag($r['error']).'">'.$langs->trans('SchoolStatusError').'</span>';
	} else {
		print $langs->trans('SchoolStatusPending');
	}
	print '</td></tr>';
}
if (!$list && $error === '') {
	print '<tr class="oddeven"><td colspan="5" class="opacitymedium">'.$langs->trans('SchoolNoParent').'</td></tr>';
}
print '</table>';
print schoolPager($_SERVER['PHP_SELF'], $pgQuery, $total, $pg['limit'], $pg['page']);

schoolHelpToggle();

llxFooter();
$db->close();
