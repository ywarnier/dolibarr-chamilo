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
 * \ingroup chamilo
 * \brief   Helpers that need Dolibarr: pages, rights, settings, Chamilo client.
 */

require_once __DIR__.'/schoollogic.lib.php';

/**
 * Load the module language file.
 */
function schoolLoadLangs(): void
{
	global $langs;
	// The module's own file, and the core files that hold the few words the pages reuse (third party, contact, invoice, order, create).
	$langs->loadLangs(array('chamilo@chamilo', 'companies', 'bills', 'products', 'orders'));
}

/**
 * First call of every page: languages, module enabled, read right.
 */
function schoolStartPage(): void
{
	schoolLoadLangs();
	if (!isModEnabled('chamilo')) {
		accessforbidden();
	}
	schoolRequireRight('read');
}

/** Stylesheet of the module, to give to llxHeader(). */
const SCHOOL_CSS = '/chamilo/css/chamilo.css';

/**
 * An explanation, as opposed to a label, a warning or a report. Longer than 12 words it is hidden until the "?" button of
 * the page is clicked; shorter, it stays visible. A warning, an error or a confirmation is not an explanation: print it
 * as such, not with this function.
 *
 * @param string $html  Text (already escaped or translated)
 * @param string $tag   Element: p, div or span
 * @param bool   $break For a span put after a field: also hide (or print) the line break before it
 * @return string HTML
 */
function schoolHelp(string $html, string $tag = 'p', bool $break = false): string
{
	global $schoolHelpCount;
	$long = schoolWordCount($html) > 12;
	if ($long) {
		$schoolHelpCount = (int) $schoolHelpCount + 1;
	}
	$class = 'opacitymedium'.($long ? ' school-help' : '');
	return ($break ? '<br'.($long ? ' class="school-help"' : '').'>' : '').'<'.$tag.' class="'.$class.'">'.$html.'</'.$tag.'>';
}

/**
 * The "?" button that shows and hides the explanations of the page, at the right of its title bar. Call it before
 * llxFooter(). Nothing is printed when the page has no hidden explanation.
 */
function schoolHelpToggle(): void
{
	global $schoolHelpCount, $langs;
	if ((int) $schoolHelpCount <= 0) {
		return;
	}
	$label = $langs->transnoentities('SchoolHelpToggle');
	$config = array('label' => $label, 'icon' => img_picto($label, 'fa-question-circle', 'class="valignmiddle"'));
	print '<script nonce="'.dol_escape_htmltag(getNonce()).'">(function () {';
	print 'var cfg = '.json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP).';';
	print 'var button = document.createElement("button");';
	print 'button.type = "button"; button.className = "school-help-toggle"; button.title = cfg.label; button.setAttribute("aria-label", cfg.label); button.setAttribute("aria-pressed", "false"); button.innerHTML = cfg.icon;';
	print 'button.addEventListener("click", function () { var on = document.body.classList.toggle("school-show-help"); button.setAttribute("aria-pressed", on ? "true" : "false"); });';
	print 'var bar = document.querySelector(".table-fiche-title");';
	print 'if (bar && bar.rows && bar.rows.length > 0) {';
	print 'var cell = bar.querySelector("td.col-right");';
	print 'if (!cell) { cell = bar.rows[0].insertCell(-1); cell.className = "nobordernopadding valignmiddle right col-right"; }';
	print 'cell.appendChild(button);';
	print '} else { button.className += " school-help-toggle-fixed"; document.body.appendChild(button); }';
	print '}());</script>';
}

/**
 * Refuse the page unless the user holds the right.
 *
 * @param string $perm read, write, delete, sync or setup
 */
function schoolRequireRight(string $perm): void
{
	global $user;
	if (!$user->hasRight('chamilo', $perm)) {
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
		'students' => array('chamilo', 'write'),
		'teachers' => array('user', 'user', 'creer'),
		'parents' => array('societe', 'creer'),
	);
	if (!isset($needs[$kind])) {
		accessforbidden();
	}
	if ($kind === 'students' ? !$user->hasRight('chamilo', 'write') : ($kind === 'teachers' ? !$user->hasRight('user', 'user', 'creer') : (!$user->hasRight('societe', 'creer') || !$user->hasRight('societe', 'contact', 'creer')))) {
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
	if (!$user->hasRight('chamilo', 'sync')) {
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

/**
 * A bar chart as an inline SVG (no library, scales to the width of the page). A month without a figure (null) leaves a gap.
 *
 * @param string                         $title  Title, also the text for assistive technologies
 * @param list<array{month:string,value:?int}> $points Months (YYYY-MM) and values, oldest first
 * @return string HTML
 */
function schoolBarChart(string $title, array $points): string
{
	global $langs;
	$known = array_filter(array_column($points, 'value'), static function ($v) {
		return $v !== null;
	});
	$out = '<div class="schoolchart"><div class="schoolchart-title">'.dol_escape_htmltag($title).'</div>';
	if (!$known) {
		return $out.'<div class="opacitymedium">'.$langs->trans('SchoolChartNoData').'</div></div>';
	}
	$max = max(1, (int) max($known));
	$w = 600;
	$h = 190;
	$top = 22;
	$bottom = 26;
	$n = count($points);
	$slot = $w / max(1, $n);
	$barw = max(4, $slot * 0.6);
	$plot = $h - $top - $bottom;
	$svg = '<svg viewBox="0 0 '.$w.' '.$h.'" width="100%" role="img" aria-label="'.dol_escape_htmltag($title).'" style="max-width:720px;height:auto">';
	$svg .= '<line x1="0" y1="'.($h - $bottom).'" x2="'.$w.'" y2="'.($h - $bottom).'" stroke="currentColor" stroke-opacity="0.25"/>';
	foreach ($points as $i => $p) {
		$x = $i * $slot + ($slot - $barw) / 2;
		$month = (int) substr($p['month'], 5, 2);
		$label = $langs->trans('MonthShort'.sprintf('%02d', $month)).' '.substr($p['month'], 2, 2);
		if ($p['value'] !== null) {
			$bh = $p['value'] / $max * $plot;
			$svg .= '<g><title>'.dol_escape_htmltag($label.': '.$p['value']).'</title>';
			$svg .= '<rect x="'.round($x, 1).'" y="'.round($h - $bottom - $bh, 1).'" width="'.round($barw, 1).'" height="'.round($bh, 1).'" rx="2" fill="var(--colortextlink, #0b5ed7)" fill-opacity="0.85"/>';
			$svg .= '<text x="'.round($x + $barw / 2, 1).'" y="'.round($h - $bottom - $bh - 5, 1).'" text-anchor="middle" font-size="11" fill="currentColor">'.$p['value'].'</text></g>';
		}
		$svg .= '<text x="'.round($x + $barw / 2, 1).'" y="'.($h - 8).'" text-anchor="middle" font-size="10" fill="currentColor" fill-opacity="0.7">'.dol_escape_htmltag($label).'</text>';
	}
	return $out.$svg.'</svg></div>';
}
