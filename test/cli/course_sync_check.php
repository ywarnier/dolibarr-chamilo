<?php
declare(strict_types=1);

/**
 * \file    test/cli/course_sync_check.php
 * \ingroup chamilo
 * \brief   Creation and edition of courses in Dolibarr and their push to Chamilo, against a fake Chamilo that records
 *          the calls: one POST only (even when the push is repeated or fails once), the Chamilo id, code and language
 *          kept, a PATCH for an edition, the extra fields written or cleared, a change waiting in Dolibarr not
 *          overwritten by an import. Chamilo is not called. Everything is rolled back at the end.
 *
 * Usage: php test/cli/course_sync_check.php /path/to/dolibarr/htdocs
 */

require __DIR__.'/school_cli_bootstrap.inc.php';
require_once __DIR__.'/../../class/schoolcoursesync.class.php';
require_once __DIR__.'/../../class/schoolsynclog.class.php';

/**
 * @var DoliDB $db
 * @var Conf $conf
 * @var User $user
 */

/**
 * A Chamilo that remembers its courses and extra field values, and the calls it received.
 */
class FakeChamilo extends ChamiloClient
{
	/** @var list<string> */
	public $calls = array();
	/** @var array<int,array<string,mixed>> */
	public $courses = array();
	/** @var array<string,array<int,array{id:int,value:string}>> */
	public $values = array();
	/** @var int How many next POSTs of a course fail */
	public $failPosts = 0;
	/** @var int */
	private $nextId = 9000;
	/** @var int */
	private $nextValueId = 500;

	public function __construct()
	{
		parent::__construct('http://fake.invalid', 'fake');
	}

	public function request(string $method, string $path, array $query = array(), ?array $body = null): array
	{
		$this->calls[] = $method.' '.$path.($body !== null ? ' '.json_encode($body) : '');
		$ok = static function ($data, int $status = 200): array {
			return array('ok' => true, 'status' => $status, 'data' => $data, 'error' => '', 'retryable' => false);
		};
		if ($method === 'POST' && $path === '/api/courses') {
			if ($this->failPosts > 0) {
				$this->failPosts--;
				return array('ok' => false, 'status' => 503, 'data' => null, 'error' => 'HTTP 503', 'retryable' => true);
			}
			$id = ++$this->nextId;
			$this->courses[$id] = array('id' => $id, 'title' => $body['title'], 'code' => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $body['title'])), 'visibility' => $body['visibility'], 'courseLanguage' => 'en_US');
			return $ok($this->courses[$id], 201);
		}
		if ($method === 'PATCH' && preg_match('#^/api/courses/(\d+)$#', $path, $m)) {
			$this->courses[(int) $m[1]] = array_merge($this->courses[(int) $m[1]], $body);
			return $ok($this->courses[(int) $m[1]]);
		}
		if ($method === 'GET' && $path === '/api/extra_field_values') {
			$members = array();
			foreach ($this->values[(string) $query['field']] ?? array() as $item => $v) {
				$members[] = array('id' => $v['id'], 'itemId' => $item, 'fieldValue' => $v['value']);
			}
			return $ok(array('member' => $members));
		}
		if ($method === 'POST' && $path === '/api/extra_field_values') {
			$field = (string) schoolIriId((string) $body['field']);
			$this->values[$field][(int) $body['itemId']] = array('id' => ++$this->nextValueId, 'value' => (string) $body['fieldValue']);
			return $ok(array('id' => $this->nextValueId), 201);
		}
		if ($method === 'PATCH' && preg_match('#^/api/extra_field_values/(\d+)$#', $path, $m)) {
			foreach ($this->values as $field => $rows) {
				foreach ($rows as $item => $v) {
					if ($v['id'] === (int) $m[1]) {
						$this->values[$field][$item]['value'] = (string) $body['fieldValue'];
					}
				}
			}
			return $ok(array());
		}
		return array('ok' => false, 'status' => 404, 'data' => null, 'error' => 'unexpected '.$method.' '.$path, 'retryable' => false);
	}

	/**
	 * @param string $prefix Start of the recorded calls to count
	 * @return int
	 */
	public function count(string $prefix): int
	{
		return count(array_filter($this->calls, static fn($c) => strpos($c, $prefix) === 0));
	}

	/**
	 * @param int $field Extra field id
	 * @param int $item  Chamilo course id
	 * @return string|null null when there is no value
	 */
	public function value(int $field, int $item): ?string
	{
		return $this->values[(string) $field][$item]['value'] ?? null;
	}
}

$db->begin();
$P = MAIN_DB_PREFIX;
$idField = getDolGlobalInt('SCHOOL_EF_COURSE_DOLIBARR_ID');
$priceField = getDolGlobalInt('SCHOOL_EF_COURSE_PRICE');
schoolCliCheck('the course extra fields are set up', $idField > 0 && $priceField > 0);

$sync = new SchoolCourseSync($db, $user);
$fake = new FakeChamilo();
$row = static function (int $id) use ($db, $P): ?object {
	$r = $db->query("SELECT c.*, p.label, p.price FROM {$P}chamilo_course AS c INNER JOIN {$P}product AS p ON p.rowid = c.fk_product WHERE c.rowid = ".$id);
	return $r ? ($db->fetch_object($r) ?: null) : null;
};
$jobs = static function (int $id, string $action) use ($db, $P): int {
	$r = $db->query("SELECT COUNT(*) AS n FROM {$P}chamilo_syncqueue WHERE object_type = 'course' AND object_id = ".$id." AND action = '".$db->escape($action)."' AND status = 0");
	return $r ? (int) $db->fetch_object($r)->n : -1;
};

// ---- Creation in Dolibarr
$res = $sync->createLocal(array('title' => 'ZZ Check Course', 'price' => 120.5, 'visibility' => 1));
$id = $res['id'];
schoolCliCheck('the course is created in Dolibarr', $res['error'] === '' && $id > 0);
$c = $row($id);
schoolCliCheck('it is a service with the label and the price, waiting to be sent', $c && $c->label === 'ZZ Check Course' && abs((float) $c->price - 120.5) < 0.001 && (int) $c->sync_status === 0 && (int) $c->visibility === 1 && $c->chamilo_id === null);
schoolCliCheck('a creation job is queued', $jobs($id, 'create') === 1);

// ---- Push: a failure first, then success, never two courses
$fake->failPosts = 1;
$r = $sync->push($fake, $id);
$c = $row($id);
schoolCliCheck('a failed creation is marked failed and retryable, with no Chamilo id', !$r['ok'] && $r['retryable'] && (int) $c->sync_status === 2 && $c->chamilo_id === null && $c->last_error !== null);
$r = $sync->push($fake, $id);
$c = $row($id);
schoolCliCheck('the retry creates the course once', $r['ok'] && $fake->count('POST /api/courses') === 2 && count($fake->courses) === 1);
schoolCliCheck('Chamilo gave the id, the code and the language', (int) $c->chamilo_id === 9001 && $c->code === 'ZZCHECKCOURSE' && $c->language === 'en_US' && (int) $c->sync_status === 1 && $c->last_error === null);
schoolCliCheck('the course was sent with its label and visibility', strpos($fake->calls[1], '"title":"ZZ Check Course"') !== false && strpos($fake->calls[1], '"visibility":1') !== false);
schoolCliCheck('the product id and the price are written in Chamilo', $fake->value($idField, 9001) === (string) ((int) $c->fk_product) && $fake->value($priceField, 9001) === '120.5');
$r = $sync->push($fake, $id);
schoolCliCheck('pushing again does not create another course', $r['ok'] && $fake->count('POST /api/courses') === 2 && $fake->count('PATCH /api/courses/9001') === 1);

// ---- Edition
$none = $sync->updateLocal($id, array('title' => 'ZZ Check Course', 'price' => 120.5, 'visibility' => 1));
schoolCliCheck('nothing changed: nothing queued', $none['error'] === '' && $none['changed'] === false && $jobs($id, 'update') === 0);
$kept = $sync->updateLocal($id, array('title' => 'ZZ Check Course', 'price' => 120.5, 'visibility' => null));
schoolCliCheck('no visibility given keeps the one of the course', $kept['changed'] === false && (int) $row($id)->visibility === 1);
$chg = $sync->updateLocal($id, array('title' => 'ZZ Check Course 2', 'price' => 99.0, 'visibility' => 4));
$c = $row($id);
schoolCliCheck('an edition changes the label, the price and the visibility', $chg['error'] === '' && $chg['changed'] && $c->label === 'ZZ Check Course 2' && abs((float) $c->price - 99.0) < 0.001 && (int) $c->visibility === 4);
schoolCliCheck('it waits to be sent as an update', (int) $c->sync_status === 0 && $jobs($id, 'update') === 1);
$sync->push($fake, $id);
$c = $row($id);
schoolCliCheck('the edition is a PATCH with the new label and visibility', $fake->count('PATCH /api/courses/9001') === 2 && $fake->courses[9001]['title'] === 'ZZ Check Course 2' && $fake->courses[9001]['visibility'] === 4 && (int) $c->sync_status === 1);
schoolCliCheck('the code of the course is not changed by a new label', $c->code === 'ZZCHECKCOURSE' && $fake->courses[9001]['code'] === 'ZZCHECKCOURSE');
schoolCliCheck('the new price is written in Chamilo', $fake->value($priceField, 9001) === '99');
$sync->updateLocal($id, array('title' => 'ZZ Check Course 2', 'price' => 0.0, 'visibility' => null));
$sync->push($fake, $id);
schoolCliCheck('a course taken off sale gets its price emptied in Chamilo', $fake->value($priceField, 9001) === '');
schoolCliCheck('an unknown course is refused', $sync->updateLocal(99999999, array('title' => 'x', 'price' => 0.0, 'visibility' => null))['error'] === 'SchoolErrNotFound');

// ---- A course created without price never gets an empty price value
$res2 = $sync->createLocal(array('title' => 'ZZ Free Course', 'price' => 0.0, 'visibility' => 0));
$sync->push($fake, $res2['id']);
$free = $row($res2['id']);
schoolCliCheck('a free course creates no price value', $fake->value($priceField, (int) $free->chamilo_id) === null && $fake->value($idField, (int) $free->chamilo_id) !== null);
schoolCliCheck('visibility 0 (closed) is sent, not dropped', strpos(implode("\n", $fake->calls), '"visibility":0') !== false && (int) $free->visibility === 0);
$other = $sync->createLocal(array('title' => 'ZZ Check Course', 'price' => 0.0, 'visibility' => 2));
schoolCliCheck('two courses with the same label get two products', $other['error'] === '' && $other['id'] !== $id && $row($other['id'])->fk_product !== $row($id)->fk_product);

// ---- Import must not overwrite a change that waits in Dolibarr
$catalog = new SchoolCatalog($db, $user);
$sync->updateLocal($id, array('title' => 'ZZ Check Course 2', 'price' => 10.0, 'visibility' => 3));
$catalog->importCourse(array('id' => 9001, 'code' => 'ZZCHECKCOURSE', 'title' => 'x', 'courseLanguage' => 'fr_FR', 'visibility' => 1));
$c = $row($id);
schoolCliCheck('a change waiting to be sent keeps its visibility and its state through an import', (int) $c->visibility === 3 && (int) $c->sync_status === 0);
schoolCliCheck('the language of Chamilo is still refreshed', $c->language === 'fr_FR');
$sync->push($fake, $id);
$catalog->importCourse(array('id' => 9001, 'code' => 'ZZCHECKCOURSE', 'title' => 'x', 'courseLanguage' => 'fr_FR', 'visibility' => 1));
$c = $row($id);
schoolCliCheck('once sent, an import takes the visibility Chamilo has', (int) $c->visibility === 1 && (int) $c->sync_status === 1);
schoolCliCheck('the import did not change the label of the product', $c->label === 'ZZ Check Course 2');

// ---- The sync log knows the type
schoolCliCheck('the sync log lists the course jobs', in_array('course', SchoolSyncLog::types(), true));

schoolCliFinish();
