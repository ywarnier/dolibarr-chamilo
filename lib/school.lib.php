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
 * \file    lib/school.lib.php
 * \ingroup school
 * \brief   Helpers that need Dolibarr: pages, rights, settings, Chamilo client.
 */

require_once __DIR__.'/schoollogic.lib.php';

/**
 * Load the module language file.
 */
function schoolLoadLangs(): void
{
	global $langs;
	// The module's own file, and the core files that hold the few words the pages reuse (third party, contact, invoice, create).
	$langs->loadLangs(array('school@school', 'companies', 'bills', 'products'));
}

/**
 * First call of every page: languages, module enabled, read right.
 */
function schoolStartPage(): void
{
	schoolLoadLangs();
	if (!isModEnabled('school')) {
		accessforbidden();
	}
	schoolRequireRight('read');
}

/**
 * Refuse the page unless the user holds the right.
 *
 * @param string $perm read, write, delete, sync or setup
 */
function schoolRequireRight(string $perm): void
{
	global $user;
	if (!$user->hasRight('school', $perm)) {
		accessforbidden();
	}
}

/**
 * Chamilo API key, decrypted. The key is stored encrypted by dolEncrypt when the core provides it.
 *
 * @return string '' when none is set
 */
function schoolGetApiKey(): string
{
	$stored = getDolGlobalString('SCHOOL_CHAMILO_API_KEY');
	if ($stored === '') {
		return '';
	}
	if (function_exists('dolDecrypt')) {
		return (string) dolDecrypt($stored);
	}
	return $stored;
}

/**
 * Store the Chamilo API key, encrypted when the core provides it.
 *
 * @param DoliDB $db  Database handler
 * @param string $key Plain key
 * @return int >0 if OK
 */
function schoolSetApiKey($db, string $key): int
{
	global $conf;
	$value = function_exists('dolEncrypt') ? (string) dolEncrypt($key) : $key;
	return dolibarr_set_const($db, 'SCHOOL_CHAMILO_API_KEY', $value, 'chaine', 0, '', (int) $conf->entity);
}

/**
 * Client built from the setup page values.
 *
 * @return ChamiloClient|null null when the URL or the key is missing
 */
function schoolGetClient(): ?ChamiloClient
{
	require_once __DIR__.'/../class/chamiloclient.class.php';
	$url = schoolNormalizeBaseUrl(getDolGlobalString('SCHOOL_CHAMILO_URL'));
	$key = schoolGetApiKey();
	if ($url === '' || $key === '') {
		return null;
	}
	return new ChamiloClient($url, $key, getDolGlobalInt('SCHOOL_CHAMILO_ALLOW_LOCAL') > 0);
}

/**
 * Run the import of students, teachers or parents from Chamilo, and tell the user what happened.
 *
 * @param string $kind 'students', 'teachers' or 'parents'
 */
function schoolRunPeopleImport(string $kind): void
{
	global $db, $user, $langs;
	schoolRequireRight('sync');
	$needs = array(
		'students' => array('school', 'write'),
		'teachers' => array('user', 'user', 'creer'),
		'parents' => array('societe', 'creer'),
	);
	if (!isset($needs[$kind])) {
		accessforbidden();
	}
	if ($kind === 'students' ? !$user->hasRight('school', 'write') : ($kind === 'teachers' ? !$user->hasRight('user', 'user', 'creer') : (!$user->hasRight('societe', 'creer') || !$user->hasRight('societe', 'contact', 'creer')))) {
		accessforbidden();
	}
	$client = schoolGetClient();
	if ($client === null) {
		setEventMessages($langs->trans('SchoolNotConfigured'), null, 'errors');
		return;
	}
	require_once __DIR__.'/../class/schoolpeopleimport.class.php';
	$import = new SchoolPeopleImport($db, $user);
	$method = 'import'.ucfirst($kind);
	$rep = $import->$method($client);
	setEventMessages($langs->trans('SchoolImportPeopleResult', $rep['created'], $rep['linked'], $rep['skipped']), null);
	if ($rep['errors']) {
		setEventMessages($langs->trans('SchoolImportErrors', count($rep['errors'])), array_slice($rep['errors'], 0, 10), 'errors');
	}
}

/**
 * The "Import from Chamilo" button of the people pages.
 *
 * @param string $self Page URL
 * @return string HTML, empty without the right
 */
function schoolPeopleImportButton(string $self): string
{
	global $langs, $user;
	if (!$user->hasRight('school', 'sync')) {
		return '';
	}
	return '<form method="POST" action="'.dol_escape_htmltag($self).'" class="inline-block"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="importchamilo">'
		.'<input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('SchoolImportFromChamilo')).'"></form> ';
}

/** Page sizes offered on the lists, and the default one. */
const SCHOOL_PAGE_SIZES = array(10, 25, 50, 100, 500);
const SCHOOL_PAGE_DEFAULT = 25;

/**
 * Page size and page number asked for in the URL.
 *
 * @return array{limit:int,page:int,offset:int}
 */
function schoolPageParams(): array
{
	$limit = GETPOSTINT('limit');
	if (!in_array($limit, SCHOOL_PAGE_SIZES, true)) {
		$limit = SCHOOL_PAGE_DEFAULT;
	}
	$page = max(1, GETPOSTINT('page'));
	return array('limit' => $limit, 'page' => $page, 'offset' => ($page - 1) * $limit);
}

/**
 * Pager of a list: the range shown, previous and next links, and the page size selector. The page asked for is brought
 * back to the last page when the list got shorter.
 *
 * @param string               $url   Page URL, without query string
 * @param array<string,string> $query Parameters to keep (menu, search...), without limit and page
 * @param int                  $total Number of rows in the whole list
 * @param int                  $limit Page size
 * @param int                  $page  Page number, from 1
 * @return string HTML
 */
function schoolPager(string $url, array $query, int $total, int $limit, int $page): string
{
	global $langs;
	$pages = max(1, (int) ceil($total / $limit));
	$page = min(max(1, $page), $pages);
	$link = static function (int $p) use ($url, $query, $limit): string {
		return dol_escape_htmltag($url.'?'.http_build_query($query + array('limit' => $limit, 'page' => $p)));
	};

	$out = '<div class="paginationbar right" style="margin: 6px 0">';
	$from = $total === 0 ? 0 : ($page - 1) * $limit + 1;
	$out .= '<span class="opacitymedium">'.$langs->trans('SchoolPagerRange', $from, min($total, $page * $limit), $total).'</span> &nbsp; ';
	$out .= $page > 1 ? '<a class="paginationprevious" href="'.$link($page - 1).'">&laquo;</a> ' : '<span class="opacitymedium">&laquo;</span> ';
	$out .= '<span>'.$langs->trans('SchoolPagerPage', $page, $pages).'</span> ';
	$out .= $page < $pages ? '<a class="paginationnext" href="'.$link($page + 1).'">&raquo;</a> ' : '<span class="opacitymedium">&raquo;</span> ';

	$out .= '<form method="GET" action="'.dol_escape_htmltag($url).'" class="inline-block">';
	foreach ($query as $k => $v) {
		$out .= '<input type="hidden" name="'.dol_escape_htmltag((string) $k).'" value="'.dol_escape_htmltag((string) $v).'">';
	}
	$out .= '<select name="limit" class="flat" title="'.dol_escape_htmltag($langs->trans('SchoolPagerPerPage')).'" onchange="this.form.submit()">';
	foreach (SCHOOL_PAGE_SIZES as $size) {
		$out .= '<option value="'.$size.'"'.($size === $limit ? ' selected' : '').'>'.$size.'</option>';
	}
	$out .= '</select><noscript> <input type="submit" class="button smallpaddingimp" value="OK"></noscript></form></div>';
	return $out;
}
