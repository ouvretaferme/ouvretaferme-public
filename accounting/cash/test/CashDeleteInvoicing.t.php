<?php
namespace cash;

/**
 * Le règlement d'une facture électronique qui entre au cahier en plusieurs lignes, son trop-payé ou un second taux de
 * TVA à part, s'en retire d'un seul geste, quelle que soit la ligne supprimée : il revient « à importer » une fois, et
 * son nouvel import rend le cahier tel qu'il était. Le défaut a été relevé le 2026-12-15 : la ligne supprimée partait
 * seule.
 *
 * Le décor se monte dans la transaction de la méthode.
 *
 * Lancement : dev/test package=cash file=CashDeleteInvoicing
 */
class CashDeleteInvoicingTest extends RegisterFixtureTest {

	public function init(): void {

		parent::init();

		// Les règlements de facture électronique lisent la structure connectée, avec toute sa sélection
		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(static::STRUCTURE)
			->get();

		\structure\Structure::setConnected($this->eStructure);

	}

	protected function getMethod(): \payment\Method {
		return $this->once('method', fn() => $this->createMethod());
	}

	private function getMethodOther(): \payment\Method {
		return $this->once('methodOther', fn() => $this->createMethod());
	}

	private function getRegister(): Register {
		return $this->once('register', fn() => $this->createRegisterOpen(1000.0));
	}

	private function setRegime(string $accountingMode, bool $hasVat): void {
		$this->applyRegime(\financialYear\FinancialYearLib::getFinancialYearForDate(\Clock::date(), \financialYear\FinancialYearLib::getAll()), $accountingMode, $hasVat);
	}

	/** Une facture électronique du jour, une ligne par taux : `$amounts` donne le montant hors taxe de chacun. */
	private function createInvoicing(string $direction = \invoicing\Invoicing::IN, int $type = 380, array $amounts = ['0' => 120.0]): \invoicing\Invoicing {

		$partnerId = 990000000 + mt_rand(0, 9999999);

		$vatByRate = [];

		foreach($amounts as $vatRate => $amount) {
			$vatByRate[] = ['vatRate' => (float)$vatRate, 'amount' => $amount, 'vat' => round($amount * (float)$vatRate / 100, 2)];
		}

		$priceExcludingVat = array_sum($amounts);
		$vat = array_sum(array_column($vatByRate, 'vat'));

		$eInvoicing = new \invoicing\Invoicing([
			'partnerId' => $partnerId,
			'partner' => $this->getPartner(),
			'direction' => $direction,
			'profile' => \invoicing\Invoicing::FINAL,
			'number' => 'DECOR-'.$partnerId,
			'type' => $type,
			'date' => \Clock::date(),
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'seller' => $this->getThirdParty(),
			'buyer' => $this->getThirdParty(),
			'invoice' => new \selling\Invoice(),
			'priceExcludingVat' => $priceExcludingVat,
			'priceIncludingVat' => $priceExcludingVat + $vat,
			'netPriceIncludingVat' => $priceExcludingVat + $vat,
			'hasVat' => ($vat > 0.0),
			'vat' => $vat,
			'vatByRate' => $vatByRate,
			'pdpStatus' => \invoicing\InvoicingSetting::STATUS_RECEIVED,
			'createdAt' => date('Y-m-d H:i:s'),
		]);

		\invoicing\InvoicingLib::create($eInvoicing);

		foreach($vatByRate as $position => ['vatRate' => $vatRate, 'amount' => $amount, 'vat' => $vatLine]) {

			$eLine = new \invoicing\Line([
				'invoicing' => $eInvoicing,
				'identifier' => (string)($position + 1),
				'name' => 'Fournitures',
				'description' => '',
				'netPriceExcludingVat' => $amount,
				'netPriceIncludingVat' => $amount + $vatLine,
				'vatRate' => $vatRate,
				'accountNumber' => NULL,
			]);

			\invoicing\Line::model()->insert($eLine);

		}

		return $eInvoicing;

	}

	private function createPayment(\invoicing\Invoicing $eInvoicing, float $amount, \payment\Method $eMethod = new \payment\Method()): \payment\Payment {

		if($eMethod->empty()) {
			$eMethod = $this->getMethod();
		}

		$ePayment = new \payment\Payment([
			'method' => $eMethod,
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]);

		// Le montant payé de la facture, dont se déduit son trop-payé, s'écrit avec le règlement
		\payment\PaymentTransactionLib::createForTransaction(\invoicing\InvoicingLib::getById($eInvoicing['id']), $ePayment);

		return $ePayment;

	}

	private function import(\payment\Payment $ePayment, Register $eRegister = new Register()): void {

		if($eRegister->empty()) {
			$eRegister = $this->getRegister();
		}

		$this->assertTrue(SuggestionLib::import(RegisterLib::getById($eRegister['id']), Cash::INVOICING, $ePayment['id'])->notEmpty(), 'le règlement s\'importe');

	}

	/** Les lignes vivantes du règlement, dans l'ordre de leur création. */
	private function getCashes(\payment\Payment $ePayment): \Collection {

		return Cash::model()
			->select(Cash::getSelection())
			->wherePayment($ePayment)
			->whereStatus('!=', Cash::DELETED)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/** @return list<float> */
	private function getAmounts(\payment\Payment $ePayment): array {
		return $this->getCashes($ePayment)->makeArray(fn($eCash) => $eCash->getSignedAmountIncludingVat());
	}

	private function assertWaiting(\payment\Payment $ePayment, string $label): void {

		$ePaymentReleased = \payment\Payment::model()
			->select(['cash', 'register', 'cashStatus', 'locked'])
			->whereId($ePayment['id'])
			->get();

		$this->assertEquals([], $this->getAmounts($ePayment), $label.'aucune ligne du règlement ne reste au cahier');
		$this->assertEquals(\payment\Payment::WAITING, $ePaymentReleased['cashStatus'], $label.'le règlement revient en attente');
		$this->assertTrue($ePaymentReleased['cash']->empty() and $ePaymentReleased['register']->empty(), $label.'sans ligne ni cahier');
		$this->assertFalse($ePaymentReleased['locked'], $label.'et se modifie de nouveau');

	}

	private function assertImported(\payment\Payment $ePayment, string $label): void {

		$this->assertEquals(
			\payment\Payment::VALID,
			\payment\Payment::model()->select('cashStatus')->whereId($ePayment['id'])->get()['cashStatus'],
			$label
		);

	}

	/** Pour chaque ligne, un règlement importé, la ligne supprimée, puis le règlement réimporté. */
	private function assertEachLineReleasesThePayment(\Closure $createPayment, array $amounts, string $label): void {

		foreach(array_keys($amounts) as $position) {

			$labelLine = $label.'ligne '.($position + 1).' supprimée : ';

			$ePayment = $createPayment();

			$this->import($ePayment);
			$this->assertEquals($amounts, $this->getAmounts($ePayment), $label.'les lignes du règlement');

			CashLib::delete($this->getCashes($ePayment)->slice($position, 1)->first());

			$this->assertWaiting($ePayment, $labelLine);

			$suggested = array_count_values(SuggestionLib::getForInvoicing(RegisterLib::getById($this->getRegister()['id']), \Clock::date(), \Clock::date())->getColumn('reference'));
			$this->assertEquals(1, $suggested[$ePayment['id']] ?? 0, $labelLine.'le règlement est proposé une fois');

			$this->import($ePayment);
			$this->assertEquals($amounts, $this->getAmounts($ePayment), $labelLine.'son nouvel import rend les mêmes lignes');

		}

	}

	public function testOverpaidInvoicingLeavesAsAWhole(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode, $hasVat);

			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', ';
			$ePayment = new \payment\Payment();

			$this->assertEachLineReleasesThePayment(
				function() use(&$ePayment) {
					$ePayment = $this->createPayment($this->createInvoicing(), 130.0);
					return $ePayment;
				},
				[-120.0, -10.0],
				$label
			);

			$this->assertEquals([$hasVat, $hasVat], $this->getCashes($ePayment)->getColumn('hasVat'), $label.'les deux lignes s\'enregistrent avec l\'assujettissement de la structure');

		});

	}

	/** Une facture émise par la plateforme et l'avoir d'une facture reçue entrent au cahier, l'avoir d'une émise en sort. */
	public function testEachDirectionLeavesAsAWhole(): void {

		$this->assertEachLineReleasesThePayment(fn() => $this->createPayment($this->createInvoicing(\invoicing\Invoicing::OUT), 130.0), [120.0, 10.0], 'facture émise, ');
		$this->assertEachLineReleasesThePayment(fn() => $this->createPayment($this->createInvoicing(type: 381), 130.0), [120.0, 10.0], 'avoir reçu, ');
		$this->assertEachLineReleasesThePayment(fn() => $this->createPayment($this->createInvoicing(\invoicing\Invoicing::OUT, 381), 130.0), [-120.0, -10.0], 'avoir émis, ');

	}

	/** Deux taux font deux lignes d'un règlement sans trop-payé. */
	public function testEachRateLeavesAsAWhole(): void {

		$this->assertEachLineReleasesThePayment(
			fn() => $this->createPayment($this->createInvoicing(amounts: ['5.5' => 100.0, '20' => 50.0]), 165.50),
			[-105.50, -60.0],
			'deux taux, '
		);

	}

	/** La confirmation annonce le règlement et non la facture : un autre règlement de la même facture garde ses lignes. */
	public function testOtherPaymentOfTheInvoicingStays(): void {

		$eInvoicing = $this->createInvoicing();

		$ePaymentFirst = $this->createPayment($eInvoicing, 60.0);
		$ePaymentOverpaid = $this->createPayment($eInvoicing, 70.0);

		$this->import($ePaymentFirst);
		$this->import($ePaymentOverpaid);

		$amountsFirst = $this->getAmounts($ePaymentFirst);
		$this->assertEquals(-130.0, round(array_sum($amountsFirst) + array_sum($this->getAmounts($ePaymentOverpaid)), 2), 'les deux règlements au cahier');
		$this->assertEquals(2, $this->getCashes($ePaymentOverpaid)->count(), 'le second en deux lignes');

		CashLib::delete($this->getCashes($ePaymentOverpaid)->first());

		$this->assertWaiting($ePaymentOverpaid, 'second règlement : ');
		$this->assertEquals($amountsFirst, $this->getAmounts($ePaymentFirst), 'le premier règlement garde sa ligne');
		$this->assertImported($ePaymentFirst, 'et reste importé');

	}

	/** Deux lignes sans règlement n'ont rien en commun : supprimer l'une laisse l'autre. */
	public function testLineWithoutPaymentLeavesAlone(): void {

		$cashes = [];

		foreach([0, 1] as $position) {

			$ePayment = $this->createPayment($this->createInvoicing(), 120.0);
			$this->import($ePayment);

			$eCash = $this->getCashes($ePayment)->first();

			// Sans le Lib : le produit n'écrit pas de ligne de facture électronique sans son règlement
			Cash::model()->update($eCash, ['payment' => new \payment\Payment()]);

			$cashes[$position] = $eCash['id'];

		}

		CashLib::delete(CashLib::getById($cashes[0]));

		$this->assertEquals(Cash::DELETED, CashLib::getById($cashes[0])['status'], 'la ligne désignée est supprimée');
		$this->assertEquals(Cash::DRAFT, CashLib::getById($cashes[1])['status'], 'l\'autre ligne sans règlement reste');

	}

	public function testOtherRegisterStays(): void {

		$eInvoicing = $this->createInvoicing();
		$eRegisterOther = $this->createRegisterOpen(1000.0, $this->getMethodOther());

		$ePayment = $this->createPayment($eInvoicing, 130.0);
		$ePaymentOther = $this->createPayment($eInvoicing, 20.0, $this->getMethodOther());

		$this->import($ePayment);
		$this->import($ePaymentOther, $eRegisterOther);

		$amountsOther = $this->getAmounts($ePaymentOther);

		CashLib::delete($this->getCashes($ePayment)->first());

		$this->assertWaiting($ePayment, 'premier cahier : ');
		$this->assertEquals($amountsOther, $this->getAmounts($ePaymentOther), 'l\'autre cahier garde ses lignes');
		$this->assertImported($ePaymentOther, 'et son règlement reste importé');

	}

	/** La date d'une ligne en brouillon se modifie : l'une peut être validée quand l'autre attend encore. */
	public function testValidatedLineStays(): void {

		foreach([0, 1] as $position) {

			$ePayment = $this->createPayment($this->createInvoicing(), 130.0);
			$this->import($ePayment);

			$cCash = $this->getCashes($ePayment);
			$eCashValidated = $cCash->slice($position, 1)->first();
			$eCashDraft = $cCash->slice(1 - $position, 1)->first();

			$eCashValidated['date'] = date('Y-m-d', strtotime(\Clock::date().' - 1 DAY'));
			CashLib::update($eCashValidated, ['date']);
			CashLib::validateUntilDate($this->getRegister(), $eCashValidated['date']);

			CashLib::delete($eCashDraft);

			$this->assertEquals([$eCashValidated->getSignedAmountIncludingVat()], $this->getAmounts($ePayment), 'ligne '.($position + 1).' validée : elle reste seule au cahier');
			$this->assertEquals(Cash::VALID, $this->getCashes($ePayment)->first()['status'], 'ligne '.($position + 1).' validée : et le reste');

		}

	}

	/**
	 * Une ligne datée dans un exercice clos ne se supprime pas seule (`Cash::acceptDelete()`) : elle ne part pas non plus
	 * avec l'autre ligne de son règlement, et le geste entier est refusé. Un cahier relié n'a pas de cas à part : les
	 * lignes d'un règlement sont toutes de son cahier, que la ligne désignée a déjà fait refuser.
	 */
	public function testLineOnClosedFinancialYearHoldsThePayment(): void {

		$dateClosed = $this->financialYearByYear((string)(substr(\Clock::date(), 0, 4) - 1))['endDate'];

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($dateClosed) {

			$this->setRegime($accountingMode, $hasVat);

			foreach([0, 1] as $position) {

				$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', ligne '.($position + 1).' dans l\'exercice clos : ';

				$ePayment = $this->createPayment($this->createInvoicing(), 130.0);
				$this->import($ePayment);

				$cCash = $this->getCashes($ePayment);
				$this->assertEquals([$hasVat, $hasVat], $cCash->getColumn('hasVat'), $label.'les deux s\'enregistrent avec l\'assujettissement de la structure');

				$eCashClosed = $cCash->slice($position, 1)->first();
				$eCashDesignated = $cCash->slice(1 - $position, 1)->first();

				// La date d'un brouillon de règlement se modifie, jusque dans un exercice clos que le cahier n'a pas encore validé
				$eCashClosed['date'] = $dateClosed;
				CashLib::update($eCashClosed, ['date']);

				$this->assertFalse(CashLib::getById($eCashClosed['id'])->acceptDelete(), $label.'elle ne se supprime pas seule');
				$this->assertTrue(CashLib::getById($eCashDesignated['id'])->acceptDelete(), $label.'l\'autre se supprimerait seule');

				$getPayment = fn() => \payment\Payment::model()->select(['cash', 'register', 'cashStatus', 'locked'])->whereId($ePayment['id'])->get();
				$ePaymentBefore = $getPayment();

				$fw = new \FailWatch();
				CashLib::delete($eCashDesignated);

				$this->assertTrue($fw->has('Cash::deleteSiblingClosed'), $label.'le geste est refusé : '.$fw);
				$this->assertEquals([Cash::DRAFT, Cash::DRAFT], $this->getCashes($ePayment)->getColumn('status'), $label.'les deux lignes restent en brouillon');
				$ePaymentAfter = $getPayment();

				$this->assertEquals(\payment\Payment::VALID, $ePaymentAfter['cashStatus'], $label.'le règlement reste importé');
				$this->assertTrue(
					$ePaymentAfter['cash']->is($ePaymentBefore['cash']) and
					$ePaymentAfter['register']->is($ePaymentBefore['register']) and
					$ePaymentAfter['locked'] === $ePaymentBefore['locked'],
					$label.'tel qu\'il était'
				);

			}

		});

	}

	public function testDeactivatedRegisterReleasesThePayment(): void {

		$ePayment = $this->createPayment($this->createInvoicing(), 130.0);
		$this->import($ePayment);

		$eRegister = RegisterLib::getById($this->getRegister()['id']);
		$eRegister['status'] = Register::INACTIVE;
		RegisterLib::update($eRegister, ['status']);

		$this->assertWaiting($ePayment, 'cahier désactivé : ');

	}

}
?>
