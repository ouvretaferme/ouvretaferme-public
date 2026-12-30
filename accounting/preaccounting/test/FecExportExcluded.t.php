<?php
namespace preaccounting;

/**
 * L'onglet Export de la précomptabilité nomme chaque ligne de caisse que le fichier laisse de côté, avec la raison et
 * le lien de l'onglet d'import (`FecCashLib::getExcludedByCash()`, `PreaccountingUi::getExcluded()`) :
 * - une ligne dont le compte ne se déduit pas, et une ligne qui règle une vente vidée de ses articles, ne produisent
 *   aucune écriture ;
 * - une opération bancaire de caisse sans compte sort dans le fichier avec un compte vide, que la liste montre : elle
 *   n'est pas nommée comme absente ;
 * - au livre des recettes, un apport s'importe sur le compte que la forme de l'exercice donne, sans l'écrire sur la
 *   ligne. Si cette forme change ensuite, la ligne n'a plus de compte à l'export, et sa fiche ne s'ouvre plus : la
 *   raison mène alors à ses écritures. En comptabilité, une ligne sans compte ne s'importe pas.
 *
 * Il nomme de même le règlement d'une vente en autoconsommation que le fichier n'a pas, faute de contrepartie
 * (`FecSaleLib::getExcludedByPayment()`) : une société dont la fiche du client ne désigne aucun compte courant
 * d'associé, un exploitant individuel dont le 108 est désactivé. La raison mène à la fiche du client. Un règlement
 * daté hors de tout exercice n'appartient au fichier d'aucun, il n'est pas nommé.
 *
 * Décor : `FecFixtureTest`, dans la transaction du test.
 *
 * Lancement : dev/test package=preaccounting file=FecExportExcluded
 */
class FecExportExcludedTest extends FecFixtureTest {

	const WITHOUT_VAT = ['amountExcludingVat' => NULL, 'vat' => NULL, 'vatRate' => NULL, 'hasVat' => FALSE];

	/** Une EARL : une société, dont la contrepartie est le compte courant que la fiche du client désigne. */
	const LEGAL_CATEGORY_COMPANY = 6598;

	public function testEachRegimeTheExportNamesTheExcludedLines(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);

			$eCashOther = $this->createCash(\cash\Cash::OTHER, \cash\Cash::CREDIT, 30.0, self::WITHOUT_VAT);
			$eCashZero = $this->createEmptiedSale();
			$eCashBank = $this->createCash(\cash\Cash::BANK_MANUAL, \cash\Cash::DEBIT, 40.0, self::WITHOUT_VAT);

			$fec = $this->export();
			$cCashExcluded = $fec['cCashExcluded'];

			$this->assertTrue($cCashExcluded->offsetExists($eCashOther['id']), $label.' : la recette sans compte est nommée');
			$this->assertEquals(ImportLib::IGNORED_MISSING_CASH_ACCOUNT, $cCashExcluded[$eCashOther['id']]['ignoredReason'] ?? NULL, $label.' : faute de compte');

			$this->assertTrue($cCashExcluded->offsetExists($eCashZero['id']), $label.' : le règlement d\'une vente vidée est nommé');
			$this->assertEquals(ImportLib::IGNORED_ZERO_DOCUMENT, $cCashExcluded[$eCashZero['id']]['ignoredReason'] ?? NULL, $label.' : la vente est à corriger');

			$this->assertFalse($cCashExcluded->offsetExists($eCashBank['id']), $label.' : l\'opération bancaire sort dans le fichier, elle n\'est pas nommée');
			$this->assertTrue($this->getLines($fec['operations'], $eCashBank) !== [], $label.' : ses écritures sont dans le fichier');

			$html = new PreaccountingUi()->getExcluded($this->getStructureAccounting(), $cCashExcluded, new \Collection());

			$this->assertTrue(str_contains($html, \cash\CashUi::getUrl($cCashExcluded[$eCashOther['id']])), $label.' : la recette mène à sa fiche, lu : '.$html);
			$this->assertTrue(str_contains($html, \selling\SaleUi::url($eCashZero['sale'])), $label.' : le règlement mène à la vente, lu : '.$html);
			$this->assertTrue(str_contains($html, encode(\cash\CashUi::getName($eCashZero))), $label.' : et le nomme');

		});

	}

	public function testEachRegimeAnImportedLineWithoutAccountLeadsToItsEntries(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);
			$this->setLegalCategory(\structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$eCash = $this->createCash(\cash\Cash::PRIVATE, \cash\Cash::CREDIT, 25.0, self::WITHOUT_VAT);

			// Sans build() : la ligne sans compte est celle qu'un cahier sans compte exigé laisse passer
			\cash\Cash::model()->update($eCash, ['accountNumber' => NULL]);

			$this->importCash();

			$eCash = $this->getCashForFec($eCash['id']);

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
				$this->assertEquals(NULL, $eCash['accountingHash'], $label.' : en comptabilité, une ligne sans compte ne s\'importe pas');
				return;
			}

			$this->assertTrue($eCash['accountingHash'] !== NULL, $label.' : au livre des recettes, l\'apport s\'importe au compte de l\'exploitant');
			$this->assertEquals(NULL, $eCash['accountNumber'], $label.' : sans que la ligne le porte');

			// La forme de l'exercice change après l'import : aucun compte ne se déduit plus (`Cash::getPrivateAccount()`)
			$this->setLegalCategory(\structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE);

			$cCashExcluded = $this->export()['cCashExcluded'];

			$this->assertTrue($cCashExcluded->offsetExists($eCash['id']), $label.' : l\'export n\'a plus de compte pour la ligne');
			$this->assertFalse($cCashExcluded[$eCash['id']]->acceptAccountCompletion(), $label.' : et sa fiche ne l\'ouvre pas');

			$html = new PreaccountingUi()->getExcluded($this->getStructureAccounting(), $cCashExcluded, new \Collection());

			$this->assertFalse(str_contains($html, \cash\CashUi::getUrl($eCash)), $label.' : l\'écran ne mène pas à la fiche, lu : '.$html);
			$this->assertTrue(str_contains($html, '&hash='.$eCash['accountingHash']), $label.' : il mène aux écritures de la ligne, lu : '.$html);

		});

	}

	public function testEachRegimeTheExportNamesTheSelfConsumptionPaymentsWithoutCounterpart(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);
			$this->setHasVat($hasVat);
			$this->setLegalCategory(self::LEGAL_CATEGORY_COMPANY);

			$eAccountAssociate = $this->getAssociateAccount();

			$eSaleWithout = $this->createSelfConsumptionSale(NULL, \Clock::date());
			$eSaleWith = $this->createSelfConsumptionSale($eAccountAssociate['class'], \Clock::date());
			$eSaleOutside = $this->createSelfConsumptionSale(NULL, '2099-06-15');

			$fec = $this->export();
			$cPaymentExcluded = $fec['cPaymentExcluded'];

			$ePaymentWithout = $eSaleWithout['cPayment']->first();

			$this->assertEquals([$ePaymentWithout['id']], $cPaymentExcluded->getIds(), $label.' : seul le règlement sans compte courant est nommé');
			$this->assertEquals(ImportLib::IGNORED_SELF_CONSUMPTION_ACCOUNT, $cPaymentExcluded[$ePaymentWithout['id']]['ignoredReason'], $label.' : faute de compte courant');
			$this->assertEquals([], $this->getSaleLines($fec['operations'], $eSaleWithout), $label.' : il n\'a aucune écriture dans le fichier');

			$labelsWith = array_column($this->getSaleLines($fec['operations'], $eSaleWith), FecLib::FEC_COLUMN_ACCOUNT_LABEL);
			$this->assertTrue(in_array(\account\AccountLabelLib::pad($eAccountAssociate['class']), $labelsWith, TRUE), $label.' : le règlement avec un compte courant crédite ce compte, lu : '.json_encode($labelsWith));

			$this->assertEquals([], $this->getSaleLines($fec['operations'], $eSaleOutside), $label.' : le règlement de 2099 n\'a pas d\'écriture');

			$html = new PreaccountingUi()->getExcluded($this->getStructureAccounting(), new \Collection(), $cPaymentExcluded);

			$this->assertTrue(str_contains($html, \selling\CustomerUi::url($eSaleWithout['customer'])), $label.' : la raison mène à la fiche du client, lu : '.$html);
			$this->assertTrue(str_contains($html, \selling\SaleUi::url($eSaleWithout)), $label.' : la ligne mène à la vente, lu : '.$html);

			// Un exploitant individuel : la contrepartie est le 108, quelle que soit la fiche
			$this->setLegalCategory(\structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$this->assertEquals([], $this->export()['cPaymentExcluded']->getIds(), $label.' : en entreprise individuelle, le 108 ouvert reçoit les deux règlements de l\'exercice');

			$this->setOwnerAccountStatus(\account\Account::INACTIVE);

			$cPaymentExcluded = $this->export()['cPaymentExcluded'];
			$ePaymentWith = $eSaleWith['cPayment']->first();

			$this->assertEquals([$ePaymentWithout['id'], $ePaymentWith['id']], $cPaymentExcluded->getIds(), $label.' : le 108 désactivé, les deux règlements de l\'exercice sont nommés');
			$this->assertEquals(ImportLib::IGNORED_SELF_CONSUMPTION_INACTIVE, $cPaymentExcluded[$ePaymentWith['id']]['ignoredReason'], $label.' : faute d\'un compte ouvert');

			$this->setOwnerAccountStatus(\account\Account::ACTIVE);

			$this->forgetSelfConsumption();

		});

	}

	/**
	 * Une vente livrée du jour à un client déclaré en autoconsommation, réglée par virement à `$paidAt` sans passer
	 * par le cahier, dont la fiche désigne `$accountNumber`.
	 */
	private function createSelfConsumptionSale(?string $accountNumber, string $paidAt): \selling\Sale {

		$eCustomer = $this->createCustomerWithThirdParty();

		// Sans le Lib : la nature et le compte se posent par l'écran comptable du client, que le cas n'a pas à traverser
		\selling\Customer::model()->update($eCustomer, [
			'accountingNature' => \selling\Customer::SELF_CONSUMPTION,
			'accountingAccountNumber' => $accountNumber,
		]);

		$eSale = $this->createSaleWithItems([[24.0, 0.0]], ['customer' => \selling\CustomerLib::getById($eCustomer['id'])], withPayment: FALSE);

		$ePayment = $this->createPayment($eSale, $eSale['priceIncludingVat'], $this->getMethodTransfer());

		// Sans le Lib : le cas date le règlement hors de l'exercice, ce que l'encaissement du jour ne fait pas
		\payment\Payment::model()->update($ePayment, ['paidAt' => $paidAt]);

		return \selling\SaleLib::getById($eSale['id']);

	}

	/** Le cas suivant de la boucle repart sans vente en autoconsommation. */
	private function forgetSelfConsumption(): void {

		// Sans le Lib : écarter un client de la comptabilité passe par l'écran des ventes, que le décor n'a pas à traverser
		\selling\Customer::model()
			->whereStructure($this->eStructure)
			->whereAccountingNature(\selling\Customer::SELF_CONSUMPTION)
			->whereAccountingIgnoredAt(NULL)
			->update(['accountingIgnoredAt' => \Clock::datetime()]);

	}

	private function setOwnerAccountStatus(string $status): void {

		// Sans le Lib : désactiver un compte par l'écran demande qu'aucune écriture ne le porte, ce que le décor ne garantit pas
		\account\Account::model()
			->whereFinancialYear($this->getFinancialYear())
			->whereClass(\account\AccountSetting::OWNER_S_ACCOUNT_CLASS)
			->update(['status' => $status]);

		\account\AccountLib::emptyCache($this->eStructure, $this->getFinancialYear());

	}

	/** Les écritures d'une vente dans le fichier. */
	private function getSaleLines(array $operations, \selling\Sale $eSale): array {

		return array_values(array_filter($operations, fn(array $operation) => $operation[FecLib::EXTRA_FEC_COLUMN_ORIGIN] === 'sale' and $operation[FecLib::EXTRA_FEC_COLUMN_ELEMENT_ID] === $eSale['id']));

	}

	private function export(): array {

		$search = new \Search(['from' => \Clock::date(), 'to' => \Clock::date()]);

		return FecLib::getExport($this->getStructureAccounting(), $search, NULL, $this->getRegister()['id']);

	}

	/** Les écritures de la ligne dans le fichier. */
	private function getLines(array $operations, \cash\Cash $eCash): array {

		return array_values(array_filter($operations, fn(array $operation) => $operation[FecLib::EXTRA_FEC_COLUMN_ORIGIN] === 'register' and $operation[FecLib::EXTRA_FEC_COLUMN_ELEMENT_ID] === $eCash['id']));

	}

	/** Une vente réglée au cahier puis vidée de ses articles, comme `FecCashZeroSaleTest`. */
	private function createEmptiedSale(): \cash\Cash {

		$eSale = $this->createSaleWithItems([[15.83, 5.5]]);
		$ePayment = \payment\PaymentLib::getById($eSale['cPayment']->first()['id']);

		$eCash = $this->createCashSelling($eSale, $ePayment, 15.83, 5.5);

		$cItem = \selling\Item::model()
			->select(\selling\Item::getSelection())
			->whereSale($eSale)
			->getCollection();

		foreach($cItem as $eItem) {
			\selling\ItemLib::delete($eItem);
		}

		return $this->getCashForFec($eCash['id']);

	}

	private function setLegalCategory(int $legalCategory): void {

		// Sans build() : la forme juridique de l'exercice se lit au répertoire des entreprises, le cas ne lit que l'export
		\financialYear\FinancialYear::model()
			->whereStartDate('<=', \Clock::date())
			->whereEndDate('>=', \Clock::date())
			->update(['legalCategory' => $legalCategory]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** L'assujettissement de la structure, écrit en base et relu par la structure connectée, qui le mémoïse. */
	private function setHasVat(bool $hasVat): void {

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

}
?>
