<?php
namespace selling;

/**
 * La fiche d'une facture dit le même déjà réglé et le même net à payer que son PDF et son Factur-X (BT-113, BT-115,
 * `\invoicing\UblBuilderLib::getPaymentAmounts()`), lus sur l'état de paiement du moment. La route `/facture/{id}` les
 * pose sur la facture avant la vue, qui ne les recalcule pas : FA049 (finale de 71,04 € après un acompte de 20 €,
 * réglée ensuite de 10 €) disait 51,04 € à la fiche et 41,04 € au PDF. Le test juge la donnée que la page prépare, et
 * rend la fiche pour prouver qu'elle passe ; l'écran se juge dans Chrome.
 *
 * Ce qui est éprouvé, sur une facture de 71,04 € : rien reçu, réglée en partie, un acompte seul, réglée en partie après
 * un acompte, payée. Hors abonnement, aucun avoir n'a sa part dans ce reste : la fiche réclame le net, et rien d'autre.
 * Celle d'un abonnement dont un avoir déduit une part : `pass/test/FinalSettled.t.php`. Les totaux de l'accueil et de la
 * liste des factures comptent chacune de ces factures pour le net que dit sa fiche, dans les mêmes cinq états.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=InvoiceNetToPay
 */
class InvoiceNetToPayTest extends \catalog\CatalogFixtureTest {

	const TOTAL = 71.04;

	protected function getTransactionModel(): \ModuleModel {
		return new InvoiceModel();
	}

	public function testRecordReadsPaymentAmounts(): void {

		foreach([
			'rien reçu' => [Invoice::NOT_PAID, NULL, NULL, [NULL, self::TOTAL], [s("À régler") => self::TOTAL]],
			'réglée en partie' => [Invoice::PARTIAL_PAID, 10.0, NULL, [10.0, 61.04], [s("Montant") => self::TOTAL, s("Déjà réglé") => 10.0, s("Net à payer") => 61.04]],
			'acompte seul' => [Invoice::NOT_PAID, NULL, 20.0, [20.0, 51.04], [s("Montant") => self::TOTAL, s("Déjà réglé") => 20.0, s("Net à payer") => 51.04]],
			'réglée en partie après un acompte' => [Invoice::PARTIAL_PAID, 10.0, 20.0, [30.0, 41.04], [s("Montant") => self::TOTAL, s("Déjà réglé") => 30.0, s("Net à payer") => 41.04]],
			'payée' => [Invoice::PAID, self::TOTAL, NULL, [self::TOTAL, 0.0], [s("Payée") => self::TOTAL]],
		] as $case => [$status, $paid, $deposit, $expected, $amounts]) {

			$eInvoice = $this->createInvoice($status, $paid, $deposit);

			[$action, $data] = $this->callPage('/facture/{id}', ['id' => (string)$eInvoice['id']]);

			if($this->assertDecorPresent($action === \ViewAction::class, $case.' : la fiche de la facture s\'ouvre') === FALSE) {
				continue;
			}

			$this->assertEquals($expected, $data->e['paymentAmounts'], $case.' : le déjà réglé et le net à payer de la fiche');
			$this->assertEquals(\invoicing\UblBuilderLib::getPaymentAmounts($data->e), $data->e['paymentAmounts'], $case.' : ceux du Factur-X');
			$this->assertEquals(NULL, $data->e['owedShown'], $case.' : aucun reste d\'abonnement');
			$this->assertEquals($amounts, $this->readInvoiceAmounts(new InvoiceUi()->getRecord($data->e)), $case.' : ce que la fiche réclame');

		}

	}

	/**
	 * Les tuiles de la liste des factures et le bloc de l'accueil comptent la facture échue pour le net que dit sa fiche :
	 * l'acompte reçu et le règlement partiel n'y sont plus à encaisser. Une facture réglée en partie n'attend pas de
	 * relance, une facture payée ne compte nulle part. La notification de l'échéance annonce le même montant, et rien pour
	 * la facture payée.
	 */
	public function testTotalsReadTheRecord(): void {

		$nothing = [0, 0.0];

		foreach([
			'rien reçu' => [Invoice::NOT_PAID, NULL, NULL, [1, self::TOTAL], $nothing],
			'réglée en partie' => [Invoice::PARTIAL_PAID, 10.0, NULL, $nothing, [1, 61.04]],
			'acompte seul' => [Invoice::NOT_PAID, NULL, 20.0, [1, 51.04], $nothing],
			'réglée en partie après un acompte' => [Invoice::PARTIAL_PAID, 10.0, 20.0, $nothing, [1, 41.04]],
			'payée' => [Invoice::PAID, self::TOTAL, NULL, $nothing, $nothing],
		] as $case => [$status, $paid, $deposit, $first, $none]) {

			$before = $this->readInvoiceTotals();

			$eInvoice = $this->createInvoice($status, $paid, $deposit);

			// Écrit sans build() : le décor veut une facture échue la veille, ce qu'aucun formulaire ne date
			Invoice::model()->update($eInvoice, ['dueDate' => date('Y-m-d', strtotime(\Clock::date().' - 1 day'))]);

			// Une facture attend soit sa relance, soit un geste à la main, soit rien
			$awaiting = ($first === $nothing) ? $none : $first;

			$this->assertEquals([
				'tuile en attente' => $awaiting,
				'tuile 1re relance' => $first,
				'accueil' => $awaiting,
				'accueil 1re relance' => $first,
				'accueil sans relance' => $none,
			], $this->readInvoiceTotals($before), $case.' : ce que les totaux y comptent');

			[, $data] = $this->callPage('/facture/{id}', ['id' => (string)$eInvoice['id']]);

			$this->assertEquals($awaiting[1], $data->e['paymentAmounts'][1], $case.' : le net que dit sa fiche');
			$this->assertEquals(($awaiting === $nothing) ? NULL : $awaiting[1], $this->readInvoiceNotified($eInvoice), $case.' : le montant qu\'annonce la notification de son échéance');

		}

	}

	/**
	 * Une facture générée de 71,04 € dans l'état de paiement du cas. `InvoiceLib::generate()` fabrique le PDF et valide
	 * sa propre transaction, ce qui romprait l'isolation : la facture s'arrête à `create()`, puis l'état généré et le
	 * paiement s'écrivent en direct, sans `build()`, qui ne connaît aucun formulaire pour ces colonnes calculées par les
	 * règlements (`PaymentTransactionLib::recalculate()`). L'acompte n'est que son montant : la fiche lit sa liste à part.
	 */
	private function createInvoice(string $status, ?float $paid, ?float $deposit): Invoice {

		$eSale = $this->createSale();
		$this->createItem($eSale, number: 1.0, unitPrice: self::TOTAL);
		$eSale = SaleLib::getById($eSale['id']);

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL);

		$eInvoice->merge([
			'customer' => $eSale['customer'],
			'status' => Invoice::CONFIRMED,
			'cSale' => new \Collection([$eSale]),
			'sales' => [$eSale['id']],
			'date' => $eSale['deliveredAt'],
		]);

		InvoiceLib::create($eInvoice);

		$eInvoice = InvoiceLib::getById($eInvoice['id']);

		$this->assertEquals(self::TOTAL, $eInvoice['priceIncludingVat'], 'prémisse : la facture vaut 71,04 € TTC');

		Invoice::model()->update($eInvoice, [
			'status' => Invoice::GENERATED,
			'paymentStatus' => $status,
			'paymentAmount' => $paid,
			'paymentDepositAmount' => $deposit,
			'netPriceIncludingVat' => round(self::TOTAL - ($deposit ?? 0.0), 2),
		]);

		return InvoiceLib::getById($eInvoice['id']);

	}

	/**
	 * Joue la page `$page` de `selling/invoice` en GET au nom de l'administrateur du décor, comme
	 * `InvoiceCreateSaleTest::callPage()`. Rend la classe de l'action levée, et les données de la vue.
	 *
	 * @return array{0: string, 1: mixed}
	 */
	private function callPage(string $page, array $get): array {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'GET');

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [$get, [], $get];

		$data = new \stdClass();
		$data->eUserOnline = \user\ConnectionLib::getOnline();

		$level = ob_get_level();
		ob_start();

		try {
			\Page::execute([['selling/invoice', $page, [], NULL]], $data);
			return ['aucune action', NULL];
		} catch(\ViewAction $action) {
			return [\ViewAction::class, new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)];
		} catch(\Action $action) {
			return [get_class($action), NULL];
		} finally {

			while(ob_get_level() > $level) {
				ob_end_clean();
			}

			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);

		}

	}

}
?>
