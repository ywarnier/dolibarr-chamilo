<?php
declare(strict_types=1);

/**
 * \file    test/cli/help_check.php
 * \ingroup chamilo
 * \brief   The contextual help: an explanation of more than 12 words is hidden until the "?" button is clicked, a short
 *          one stays visible, the button is printed only when something is hidden, and every page loads the stylesheet,
 *          prints the button and uses the helper. Nothing is written.
 *
 * Usage: php test/cli/help_check.php /path/to/dolibarr/htdocs
 */

require __DIR__.'/school_cli_bootstrap.inc.php';

/** @var Translate $langs */
global $schoolHelpCount;

$short = schoolHelp('Three short words');
schoolCliCheck('a short text stays visible', strpos($short, 'school-help') === false && strpos($short, 'opacitymedium') !== false);
schoolCliCheck('a short text is not counted', (int) $schoolHelpCount === 0);

ob_start();
schoolHelpToggle();
schoolCliCheck('no button when nothing is hidden', ob_get_clean() === '');

$long = schoolHelp('one two three four five six seven eight nine ten eleven twelve thirteen', 'div');
schoolCliCheck('a long text is hidden', strpos($long, 'class="opacitymedium school-help"') !== false && strpos($long, '<div') === 0);
$span = schoolHelp('one two three four five six seven eight nine ten eleven twelve thirteen', 'span', true);
schoolCliCheck('a long span hides its line break too', strpos($span, '<br class="school-help">') === 0);
$tagged = schoolHelp('<a href="a b c d e f g h i j k l m">Link</a> text', 'span');
schoolCliCheck('the words of a link attribute do not count', strpos($tagged, 'school-help') === false);
schoolCliCheck('long texts are counted', (int) $schoolHelpCount === 2);

ob_start();
schoolHelpToggle();
$script = (string) ob_get_clean();
schoolCliCheck('the button is printed once something is hidden', strpos($script, 'school-help-toggle') !== false && strpos($script, 'fa-question-circle') !== false);
schoolCliCheck('the button toggles the class the stylesheet shows', strpos($script, 'school-show-help') !== false && strpos((string) file_get_contents(__DIR__.'/../../css/chamilo.css'), '.school-show-help') !== false);
schoolCliCheck('the button has a translated label', $langs->transnoentities('SchoolHelpToggle') !== 'SchoolHelpToggle');

// Every page of the module: stylesheet, help button, and no explanation left outside the helper.
$root = dirname(__DIR__, 2);
$pages = array_merge(glob($root.'/*.php') ?: array(), array($root.'/admin/setup.php'));
foreach ($pages as $page) {
	$name = basename($page);
	if (!preg_match('/llxHeader\(/', (string) file_get_contents($page))) {
		continue;
	}
	$code = (string) file_get_contents($page);
	schoolCliCheck($name.' loads the stylesheet', substr_count($code, 'llxHeader(') === substr_count($code, 'array(SCHOOL_CSS)'));
	schoolCliCheck($name.' prints the help button before the footer', substr_count($code, 'llxFooter()') === substr_count($code, "schoolHelpToggle();\n") && substr_count($code, 'llxFooter()') > 0);
	schoolCliCheck($name.' has no explanation outside schoolHelp()', !preg_match('/opacitymedium">\'\.\$langs->trans\(\'\w*(Help|Hint)/', $code));
}

schoolCliFinish();
