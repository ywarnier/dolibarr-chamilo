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
 * \file    class/schoolcoursesync.class.php
 * \ingroup chamilo
 * \brief   Creation and edition of courses in Dolibarr, and push to Chamilo.
 */

require_once __DIR__.'/schoolcatalog.class.php';
require_once __DIR__.'/chamilosetup.class.php';
require_once __DIR__.'/syncqueue.class.php';

/**
 * A course created in Dolibarr is a service product plus a row of the module, then a queued job that creates the
 * Chamilo course and writes the extra fields (the Dolibarr product id, and the price when there is one). A course edited
 * in Dolibarr (its label, its price, its visibility) is sent the same way. Chamilo owns the code and the language of a
 * course: it gives them back at creation and the module never sends them. The push can be repeated safely: the Chamilo id
 * is saved as soon as the course exists, and every later step only writes what differs.
 */
class SchoolCourseSync
{
	/** @var DoliDB */
	private $db;
	/** @var User */
	private $user;

	/**
	 * @param DoliDB $db   Database handler
	 * @param User   $user User
	 */
	public function __construct($db, $user)
	{
		$this->db = $db;
		$this->user = $user;
	}

	/**
	 * Create the product and the course in Dolibarr, then queue the creation in Chamilo.
	 *
	 * @param array{title:string,price:float,visibility:int,description?:string} $data Values, already checked (schoolCheckCourseInput)
	 * @return array{id:int,error:string} School course id; error is a language key or a database message
	 */
	public function createLocal(array $data): array
	{
		global $conf;
		$P = MAIN_DB_PREFIX;

		// A reference nobody uses yet: the next row number, or the next free one when a product already has it.
		$next = 1;
		$resql = $this->db->query("SELECT MAX(rowid) AS m FROM {$P}chamilo_course");
		if ($resql && ($o = $this->db->fetch_object($resql))) {
			$next = ((int) $o->m) + 1;
		}
		do {
			$ref = 'SCH-CD-'.$next++;
			$q = $this->db->query("SELECT rowid FROM {$P}product WHERE ref = '".$this->db->escape($ref)."'");
		} while ($q && $this->db->fetch_object($q));

		$catalog = new SchoolCatalog($this->db, $this->user);
		$made = $catalog->productFor($ref, $data['title'], (string) ($data['description'] ?? 'School course created in Dolibarr'));
		if ($made['error'] !== '') {
			return array('id' => 0, 'error' => $made['error']);
		}
		if ($data['price'] > 0) {
			$product = new Product($this->db);
			if ($product->fetch($made['id']) > 0) {
				$product->updatePrice($data['price'], 'HT', $this->user);
			}
		}
		$sql = "INSERT INTO {$P}chamilo_course (entity, fk_product, visibility, sync_status, datec, fk_user_creat) VALUES ("
			.((int) $conf->entity).", ".$made['id'].", ".((int) $data['visibility']).", 0, '".$this->db->idate(dol_now())."', ".((int) $this->user->id).")";
		if (!$this->db->query($sql)) {
			return array('id' => 0, 'error' => $this->db->lasterror());
		}
		$id = (int) $this->db->last_insert_id($P.'chamilo_course');
		(new SyncQueue($this->db))->enqueue('course', $id, 'create');
		return array('id' => $id, 'error' => '');
	}

	/**
	 * Change the label, the price and the visibility of a course, then queue the change for Chamilo. Nothing is queued
	 * when nothing changed.
	 *
	 * @param int                                               $id   School course id
	 * @param array{title:string,price:float,visibility:?int} $data Values, already checked; a null visibility stays as it is
	 * @return array{changed:bool,error:string} error is a language key or a database message
	 */
	public function updateLocal(int $id, array $data): array
	{
		global $conf;
		$P = MAIN_DB_PREFIX;
		$resql = $this->db->query("SELECT c.rowid, c.fk_product, c.chamilo_id, c.visibility FROM {$P}chamilo_course AS c WHERE c.rowid = ".$id." AND c.entity = ".((int) $conf->entity));
		$c = $resql ? $this->db->fetch_object($resql) : null;
		if (!$c) {
			return array('changed' => false, 'error' => 'SchoolErrNotFound');
		}
		$product = new Product($this->db);
		if ($product->fetch((int) $c->fk_product) <= 0) {
			return array('changed' => false, 'error' => 'SchoolErrNotFound');
		}

		$changed = false;
		$this->db->begin();
		if ($data['title'] !== (string) $product->label) {
			$product->label = dol_substr($data['title'], 0, 255);
			if ($product->update((int) $product->id, $this->user) <= 0) {
				$this->db->rollback();
				return array('changed' => false, 'error' => $product->error !== '' ? $product->error : implode(', ', $product->errors));
			}
			$changed = true;
		}
		if (abs($data['price'] - (float) $product->price) > 0.004) {
			if ($product->updatePrice($data['price'], 'HT', $this->user) <= 0) {
				$this->db->rollback();
				return array('changed' => false, 'error' => $product->error !== '' ? $product->error : implode(', ', $product->errors));
			}
			$changed = true;
		}
		if ($data['visibility'] !== null && ($c->visibility === null || (int) $c->visibility !== (int) $data['visibility'])) {
			$this->db->query("UPDATE {$P}chamilo_course SET visibility = ".((int) $data['visibility'])." WHERE rowid = ".$id);
			$changed = true;
		}
		if ($changed) {
			$this->db->query("UPDATE {$P}chamilo_course SET sync_status = 0, last_error = NULL WHERE rowid = ".$id);
		}
		$this->db->commit();
		if ($changed) {
			(new SyncQueue($this->db))->enqueue('course', $id, $c->chamilo_id ? 'update' : 'create');
		}
		return array('changed' => $changed, 'error' => '');
	}

	/**
	 * Make Chamilo match the course. Safe to repeat.
	 *
	 * @param ChamiloClient $client  Client
	 * @param int           $localId School course id
	 * @return array{ok:bool,error:string,retryable:bool,hash:string}
	 */
	public function push(ChamiloClient $client, int $localId): array
	{
		$P = MAIN_DB_PREFIX;
		$fail = function (string $error, bool $retryable) use ($localId, $P): array {
			$this->db->query("UPDATE {$P}chamilo_course SET sync_status = 2, last_error = '".$this->db->escape(dol_substr($error, 0, 2000))."' WHERE rowid = ".$localId);
			return array('ok' => false, 'error' => $error, 'retryable' => $retryable, 'hash' => '');
		};

		$resql = $this->db->query("SELECT c.*, p.label, p.price FROM {$P}chamilo_course AS c INNER JOIN {$P}product AS p ON p.rowid = c.fk_product WHERE c.rowid = ".$localId);
		$c = $resql ? $this->db->fetch_object($resql) : null;
		if (!$c) {
			return array('ok' => false, 'error' => 'School course '.$localId.' not found', 'retryable' => false, 'hash' => '');
		}

		$payload = array('title' => (string) $c->label);
		if ($c->visibility !== null) {
			$payload['visibility'] = (int) $c->visibility;
		}

		// 1. The course itself. The Chamilo id is saved at once so a retry continues instead of creating a second course.
		$chamiloId = (int) $c->chamilo_id;
		$created = false;
		if ($chamiloId <= 0) {
			// Chamilo requires a visibility to create a course.
			$res = $client->request('POST', '/api/courses', array(), $payload + array('visibility' => 1));
			if (!$res['ok']) {
				return $fail('Create course: '.$res['error'], $res['retryable']);
			}
			$mapped = is_array($res['data']) ? schoolMapCourse($res['data']) : null;
			if ($mapped === null) {
				return $fail('Create course: Chamilo did not return an id and a code', false);
			}
			$chamiloId = $mapped['chamilo_id'];
			$created = true;
			$this->db->query("UPDATE {$P}chamilo_course SET chamilo_id = ".$chamiloId.", code = '".$this->db->escape($mapped['code'])."', language = ".($mapped['language'] === '' ? 'NULL' : "'".$this->db->escape($mapped['language'])."'")
				.", visibility = ".($mapped['visibility'] === null ? 'NULL' : (int) $mapped['visibility'])." WHERE rowid = ".$localId);
		} else {
			$res = $client->request('PATCH', '/api/courses/'.$chamiloId, array(), $payload);
			if (!$res['ok']) {
				return $fail('Update course: '.$res['error'], $res['retryable']);
			}
		}

		// 2. Extra fields: the Dolibarr product id, and the price (cleared when the course is no longer for sale).
		$setup = new ChamiloSetup($client);
		$idField = getDolGlobalInt('SCHOOL_EF_COURSE_DOLIBARR_ID');
		if ($idField > 0) {
			$r = $setup->setValue($idField, $chamiloId, (string) ((int) $c->fk_product));
			if (!$r['ok']) {
				return $fail('Extra field dolibarr_id: '.$r['error'], true);
			}
		}
		$price = schoolFormatPrice((float) $c->price);
		$priceField = getDolGlobalInt('SCHOOL_EF_COURSE_PRICE');
		if ($priceField > 0 && ($price !== '' || !$created)) {
			$r = $price !== '' ? $setup->setValue($priceField, $chamiloId, $price) : $setup->clearValue($priceField, $chamiloId);
			if (!$r['ok']) {
				return $fail('Extra field price: '.$r['error'], true);
			}
		}

		$this->db->query("UPDATE {$P}chamilo_course SET sync_status = 1, last_sync = '".$this->db->idate(dol_now())."', last_error = NULL WHERE rowid = ".$localId);
		return array('ok' => true, 'error' => '', 'retryable' => false, 'hash' => schoolPayloadHash($payload + array('price' => $price)));
	}
}
