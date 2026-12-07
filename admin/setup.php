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
 * \file    admin/setup.php
 * \ingroup chamilo
 * \brief   Chamilo connection settings.
 */

require_once __DIR__.'/../lib/school_bootstrap.inc.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once __DIR__.'/../class/chamilosetup.class.php';
require_once __DIR__.'/../class/schoolcatalog.class.php';
schoolLoadLangs();
if (!isModEnabled('chamilo')) {
	accessforbidden();
}
schoolRequireRight('setup');

$action = GETPOST('action', 'aZ09');

if ($action === 'save') {
	$url = schoolNormalizeBaseUrl(GETPOST('SCHOOL_CHAMILO_URL', 'alphanohtml'));
	if ($url === '') {
		setEventMessages($langs->trans('SchoolBadUrl'), null, 'errors');
	} else {
		dolibarr_set_const($db, 'SCHOOL_CHAMILO_URL', $url, 'chaine', 0, '', (int) $conf->entity);
		dolibarr_set_const($db, 'SCHOOL_CHAMILO_ALLOW_LOCAL', GETPOST('SCHOOL_CHAMILO_ALLOW_LOCAL', 'int') ? '1' : '0', 'chaine', 0, '', (int) $conf->entity);
		dolibarr_set_const($db, 'SCHOOL_BILLING_DOCUMENT', GETPOST('SCHOOL_BILLING_DOCUMENT', 'aZ09') === 'order' ? 'order' : 'invoice', 'chaine', 0, '', (int) $conf->entity);
		dolibarr_set_const($db, 'SCHOOL_CHAMILO_BRANCH_ID', (string) max(0, (int) GETPOST('SCHOOL_CHAMILO_BRANCH_ID', 'int')), 'chaine', 0, '', (int) $conf->entity);
		// An empty key field keeps the stored key.
		$key = trim(GETPOST('SCHOOL_CHAMILO_API_KEY', 'alphanohtml'));
		if ($key !== '') {
			schoolSetApiKey($db, $key);
		}
		// The role belongs to the key and the portal: it is read again at the next test or synchronization.
		dolibarr_set_const($db, 'SCHOOL_CHAMILO_KEY_ROLE_AT', '0', 'chaine', 0, '', (int) $conf->entity);
		setEventMessages($langs->trans('RecordSaved'), null);
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

if ($action === 'test') {
	$client = schoolGetClient();
	if ($client === null) {
		setEventMessages($langs->trans('SchoolNotConfigured'), null, 'errors');
	} else {
		$res = $client->ping();
		if ($res['ok']) {
			// A session manager can read sessions too: the role tells it from an administrator.
			$who = $client->keyRole();
			dolibarr_set_const($db, 'SCHOOL_CHAMILO_KEY_ROLE', $who['role'], 'chaine', 0, '', (int) $conf->entity);
			dolibarr_set_const($db, 'SCHOOL_CHAMILO_KEY_ROLE_AT', (string) dol_now(), 'chaine', 0, '', (int) $conf->entity);
			if ($who['role'] === 'session_manager') {
				setEventMessages($langs->trans('SchoolConnectionSessionManager'), null, 'warnings');
			} elseif ($who['role'] === 'other') {
				setEventMessages($langs->trans('SchoolConnectionNotAdmin'), null, 'errors');
			} else {
				setEventMessages($langs->trans('SchoolConnectionOk'), null);
			}
		} elseif ($res['status'] === 401) {
			setEventMessages($langs->trans('SchoolConnectionKeyRefused', $res['error']), null, 'errors');
		} elseif ($res['status'] === 403) {
			setEventMessages($langs->trans('SchoolConnectionNotAdmin'), null, 'errors');
		} else {
			setEventMessages($langs->trans('SchoolConnectionFailed', $res['error']), null, 'errors');
		}
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

if ($action === 'setupfields' || $action === 'pushidentity') {
	$client = schoolGetClient();
	if ($client === null) {
		setEventMessages($langs->trans('SchoolNotConfigured'), null, 'errors');
	} elseif ($action === 'setupfields') {
		$created = 0;
		$existing = 0;
		$errors = array();
		foreach ((new ChamiloSetup($client))->ensureAll($db) as $name => $r) {
			if (!$r['ok']) {
				$errors[] = $name.': '.$r['error'];
			} elseif ($r['created']) {
				$created++;
			} else {
				$existing++;
			}
		}
		setEventMessages($langs->trans('SchoolFieldsReport', $created, $existing), $errors ?: null, $errors ? 'errors' : 'mesgs');
	} else {
		$report = (new SchoolCatalog($db, $user))->pushIdentity($client);
		setEventMessages($langs->trans('SchoolPushReport', $report['courses']['created'] + $report['courses']['updated'], $report['sessions']['created'] + $report['sessions']['updated'], $report['courses']['unchanged'] + $report['sessions']['unchanged']), $report['errors'] ?: null, $report['errors'] ? 'errors' : 'mesgs');
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

llxHeader('', $langs->trans('SchoolSetup'), '', '', 0, 0, '', array(SCHOOL_CSS));
print load_fiche_titre($langs->trans('SchoolSetup'), '', 'title_setup');

print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">'.$langs->trans('SchoolChamiloConnection').'</td></tr>';
print '<tr class="oddeven"><td class="titlefield">'.$langs->trans('SchoolChamiloUrl').''.schoolHelp($langs->trans('SchoolChamiloUrlHelp'), 'span', true).'</td>';
print '<td><input type="text" class="minwidth400" name="SCHOOL_CHAMILO_URL" value="'.dol_escape_htmltag(getDolGlobalString('SCHOOL_CHAMILO_URL')).'" placeholder="https://campus.example.com"></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('SchoolChamiloApiKey').''.schoolHelp($langs->trans('SchoolChamiloApiKeyHelp'), 'span', true).'</td>';
print '<td><input type="password" class="minwidth400" name="SCHOOL_CHAMILO_API_KEY" value="" autocomplete="new-password" placeholder="'.(schoolGetApiKey() !== '' ? dol_escape_htmltag($langs->trans('SchoolKeyStored')) : 'chamilo_ext_...').'"></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('SchoolAllowLocal').''.schoolHelp($langs->trans('SchoolAllowLocalHelp'), 'span', true).'</td>';
print '<td><input type="checkbox" name="SCHOOL_CHAMILO_ALLOW_LOCAL" value="1"'.(getDolGlobalInt('SCHOOL_CHAMILO_ALLOW_LOCAL') ? ' checked' : '').'></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('SchoolBranch').''.schoolHelp($langs->trans('SchoolBranchHelp'), 'span', true).'</td><td><select name="SCHOOL_CHAMILO_BRANCH_ID"><option value="0">'.$langs->trans('SchoolBranchAuto').'</option>';
$branchClient = schoolGetClient();
$branchSet = getDolGlobalInt('SCHOOL_CHAMILO_BRANCH_ID');
$branchSeen = false;
if ($branchClient !== null) {
	$bres = $branchClient->request('GET', '/api/branches', array('itemsPerPage' => 50));
	foreach ($bres['ok'] ? ChamiloClient::members($bres['data']) : array() as $b) {
		if (empty($b['id'])) {
			continue;
		}
		$branchSeen = $branchSeen || (int) $b['id'] === $branchSet;
		print '<option value="'.((int) $b['id']).'"'.((int) $b['id'] === $branchSet ? ' selected' : '').'>'.dol_escape_htmltag((string) ($b['title'] ?? $b['name'] ?? '#'.$b['id'])).' (#'.((int) $b['id']).')</option>';
	}
}
if ($branchSet > 0 && !$branchSeen) {
	print '<option value="'.$branchSet.'" selected>#'.$branchSet.'</option>';
}
print '</select></td></tr>';
$keyRole = getDolGlobalString('SCHOOL_CHAMILO_KEY_ROLE');
$roleLabels = array('admin' => 'SchoolKeyRoleAdmin', 'session_manager' => 'SchoolKeyRoleSessionManager', 'other' => 'SchoolKeyRoleOther');
print '<tr class="oddeven"><td>'.$langs->trans('SchoolKeyRole').''.schoolHelp($langs->trans('SchoolKeyRoleHelp'), 'span', true).'</td><td>'.(isset($roleLabels[$keyRole]) ? $langs->trans($roleLabels[$keyRole]) : '<span class="opacitymedium">'.$langs->trans('SchoolKeyRoleUnknown').'</span>').'</td></tr>';
print '<tr class="liste_titre"><td colspan="2">'.$langs->trans('SchoolBilling').'</td></tr>';
$billingDoc = getDolGlobalString('SCHOOL_BILLING_DOCUMENT') === 'order' ? 'order' : 'invoice';
print '<tr class="oddeven"><td>'.$langs->trans('SchoolBillingDocument').schoolHelp($langs->trans('SchoolBillingDocumentHelp'), 'span', true).'</td><td><select name="SCHOOL_BILLING_DOCUMENT">';
print '<option value="invoice"'.($billingDoc === 'invoice' ? ' selected' : '').'>'.$langs->trans('SchoolBillingInvoices').'</option>';
print '<option value="order"'.($billingDoc === 'order' ? ' selected' : '').'>'.$langs->trans('SchoolBillingOrders').(isModEnabled('order') ? '' : ' ('.$langs->trans('SchoolBillingOrdersModuleOff').')').'</option>';
print '</select></td></tr>';
print '</table>';
print '<div class="center"><input type="submit" class="button button-save" value="'.dol_escape_htmltag($langs->trans('Save')).'"></div>';
print '</form>';

print '<br><table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">'.$langs->trans('SchoolPrepareChamilo').'</td></tr>';
$steps = array(
	'test' => array('SchoolTestConnection', 'SchoolTestConnectionHelp'),
	'setupfields' => array('SchoolCreateExtraFields', 'SchoolCreateExtraFieldsHelp'),
	'pushidentity' => array('SchoolPushIdentity', 'SchoolPushIdentityHelp'),
);
foreach ($steps as $act => $labels) {
	print '<tr class="oddeven"><td>'.$langs->trans($labels[0]).'<br><span class="opacitymedium">'.$langs->trans($labels[1]).'</span></td><td class="right nowraponall">';
	print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" class="inline-block">';
	print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="'.$act.'">';
	print '<input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans($labels[0])).'"></form></td></tr>';
}
print '<tr class="oddeven"><td>'.$langs->trans('SchoolExtraFieldIds').'</td><td class="right opacitymedium">';
$ids = array();
foreach (array_keys(ChamiloSetup::requiredFields()) as $const) {
	$ids[] = str_replace('SCHOOL_EF_', '', $const).'='.(getDolGlobalInt($const) > 0 ? getDolGlobalInt($const) : '-');
}
print dol_escape_htmltag(implode('  ', $ids)).'</td></tr>';
print '</table>';

schoolHelpToggle();

llxFooter();
$db->close();
