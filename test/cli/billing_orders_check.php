<?php
declare(strict_types=1);

/**
 * \file    test/cli/billing_orders_check.php
 * \ingroup chamilo
 * \brief   Billing with orders: a family with two paying parents is ordered, then invoiced, and what counts as billed
 *          follows the life of the documents (deleted or cancelled order = not billed, validated order = billed).
 *          Needs the Orders module enabled. Everything is rolled back at the end.
 *
 * Usage: php test/cli/billing_orders_check.php /path/to/dolibarr/htdocs
 */

require __DIR__.'/school_cli_bootstrap.inc.php';
require_once __DIR__.'/../../class/schoolbilling.class.php';

/**
 * @var DoliDB $db
 * @var Conf $conf
 * @var User $user
 */

if (!isModEnabled('order')) {
	fwrite(STDERR, "The Orders module must be enabled for this check.\n");
	exit(2);
}

$db->begin();
$P = MAIN_DB_PREFIX;
$now = "'".$db->idate(dol_now())."'";
$entity = (int) $conf->entity;

// The user of this check can do everything the billing page asks for.
$user->rights->chamilo = (object) array('invoice' => 1);
$user->rights->facture = (object) array('creer' => 1);
$user->rights->commande = (object) array('creer' => 1);

$billing = new SchoolBilling($db);
$available = SchoolBilling::availableDocuments($user);
schoolCliCheck('both documents are available', $available === array(SchoolBilling::DOC_INVOICE, SchoolBilling::DOC_ORDER));
$noOrderRight = clone $user;
$noOrderRight->rights = clone $user->rights;
$noOrderRight->rights->commande = (object) array('creer' => 0);
schoolCliCheck('without the right to create orders, only invoices', SchoolBilling::availableDocuments($noOrderRight) === array(SchoolBilling::DOC_INVOICE));
schoolCliCheck('the default is the invoice, or the first available', SchoolBilling::defaultDocument(array(SchoolBilling::DOC_ORDER)) === SchoolBilling::DOC_ORDER);

// A priced service (a course), a student, two paying parents (60 / 40) and an enrolment.
$db->query("INSERT INTO {$P}product (ref, label, entity, fk_product_type, price, price_ttc, price_base_type, tva_tx, tosell, tobuy, datec) VALUES ('ZZORD1', 'ZZ Order course', {$entity}, 1, 100, 100, 'HT', 0, 1, 0, {$now})");
$productId = (int) $db->last_insert_id($P.'product');
$db->query("INSERT INTO {$P}chamilo_course (entity, fk_product, code, datec) VALUES ({$entity}, {$productId}, 'ZZORD1', {$now})");
$courseId = (int) $db->last_insert_id($P.'chamilo_course');
$db->query("INSERT INTO {$P}chamilo_student (entity, ref, firstname, lastname, datec) VALUES ({$entity}, 'ZZST1', 'Zed', 'Order', {$now})");
$studentId = (int) $db->last_insert_id($P.'chamilo_student');
$socs = array();
foreach (array('ZZ Parent A' => 60, 'ZZ Parent B' => 40) as $name => $share) {
	$db->query("INSERT INTO {$P}societe (nom, entity, client, datec) VALUES ('".$db->escape($name)."', {$entity}, 1, {$now})");
	$soc = (int) $db->last_insert_id($P.'societe');
	$socs[$soc] = $share;
	$db->query("INSERT INTO {$P}chamilo_student_parent (fk_student, fk_soc, is_payer, payer_share, datec) VALUES ({$studentId}, {$soc}, 1, {$share}, {$now})");
}
$db->query("INSERT INTO {$P}chamilo_enrolment (entity, fk_student, fk_course, datec) VALUES ({$entity}, {$studentId}, {$courseId}, {$now})");

/**
 * @return list<array<string,mixed>> The items of the check enrolment that can be billed
 */
$mine = static function () use ($billing, $studentId): array {
	return array_values(array_filter($billing->billableEnrolments(), static fn($i) => (int) $i['student'] === $studentId));
};

$items = $mine();
schoolCliCheck('the enrolment is billable', count($items) === 1 && abs((float) $items[0]['amount'] - 100.0) < 0.001);

// ---- Orders
$done = $billing->invoice($items, array(), $user, SchoolBilling::DOC_ORDER);
schoolCliCheck('two draft orders, one per paying parent', !$done['planErrors'] && !$done['errors'] && count($done['created']) === 2);
$orders = array();
foreach ($done['created'] as $soc => $orderId) {
	$o = new Commande($db);
	$o->fetch((int) $orderId);
	$orders[(int) $soc] = $o;
}
$parts = array();
foreach ($orders as $soc => $o) {
	$parts[$soc] = round((float) $o->total_ht, 2);
}
$shareOk = true;
foreach ($socs as $soc => $share) {
	$shareOk = $shareOk && isset($parts[$soc]) && abs($parts[$soc] - $share) < 0.001;
}
schoolCliCheck('each order holds the share of its parent (60 and 40)', $shareOk);
$draft = true;
$oneLine = true;
foreach ($orders as $o) {
	$draft = $draft && (int) $o->statut === Commande::STATUS_DRAFT;
	$oneLine = $oneLine && count($o->lines) === 1 && (int) $o->lines[0]->fk_product === $productId;
}
schoolCliCheck('the orders are drafts, never validated', $draft);
schoolCliCheck('each order has one line, on the course product', $oneLine);
$rows = $db->query("SELECT COUNT(*) AS n FROM {$P}chamilo_enrolment_invoice WHERE fk_student = {$studentId} AND fk_commande IS NOT NULL AND fk_facture IS NULL");
schoolCliCheck('the link rows point to the orders', (int) $db->fetch_object($rows)->n === 2);
schoolCliCheck('an ordered enrolment is billed', $billing->isEnrolmentInvoiced($studentId, 0, $courseId) && $mine() === array());

// ---- Life of the orders
$ids = array_map(static fn($o) => (int) $o->id, $orders);
$first = (int) array_key_first($orders);
$second = (int) array_key_last($orders);
$orders[$first]->delete($user);
$offered = $mine();
schoolCliCheck('a deleted order is not billed: only its parent is offered again', count($offered) === 1);
$plan = $billing->plan($offered, array());
schoolCliCheck('the plan covers the missing parent only', array_keys($plan['invoices']) === array($first));
$db->query("UPDATE {$P}commande SET fk_statut = ".Commande::STATUS_CANCELED." WHERE rowid = ".((int) $orders[$second]->id));
schoolCliCheck('a cancelled order is not billed', count($mine()) === 1 && !$billing->isEnrolmentInvoiced($studentId, 0, $courseId));
$db->query("UPDATE {$P}commande SET fk_statut = ".Commande::STATUS_VALIDATED." WHERE rowid = ".((int) $orders[$second]->id));
$partial = $billing->invoicedPayers(SchoolBilling::KIND_ENROLMENT, $studentId, 0, $courseId, 0);
schoolCliCheck('a validated order is billed for its share', isset($partial[$second]) && abs($partial[$second] - $socs[$second]) < 0.001);

// ---- Invoices still work, and the two kinds add up
$done = $billing->invoice($mine(), array(), $user, SchoolBilling::DOC_INVOICE);
schoolCliCheck('the missing part is invoiced', !$done['planErrors'] && !$done['errors'] && array_keys($done['created']) === array($first));
$f = new Facture($db);
$f->fetch((int) $done['created'][$first]);
schoolCliCheck('the invoice is a draft with the share of the first parent', (int) $f->statut === Facture::STATUS_DRAFT && abs((float) $f->total_ht - $socs[$first]) < 0.001);
schoolCliCheck('order and invoice together cover the enrolment', $billing->isEnrolmentInvoiced($studentId, 0, $courseId));

// ---- Refused without the module or the right
$refused = $billing->createInvoices(array('invoices' => array(), 'errors' => array(), 'shares' => array()), $noOrderRight, SchoolBilling::DOC_ORDER);
schoolCliCheck('an order is refused without the right', $refused['created'] === array() && $refused['errors'] !== array());

// ---- Activities: the queries run, and an activity that does not exist has nothing billed
schoolCliCheck('activity queries run with orders', $billing->isActivityInvoiced(0, 0) === false && $billing->deleteActivity(999999) === '');

schoolCliFinish();
