<?php
namespace proof;

/**
 * La pièce autoliquidée (chantier pieces-justificatives, lot autoliquidation) : la facture d'un
 * fournisseur qui ne facture pas la TVA, que la structure doit à sa place.
 * - assujettie, la saisie propose une ligne en `VAT_AUTO_LIQUIDATION` au montant payé, qui tire à
 *   l'enregistrement la TVA déductible (445662) et la TVA due (4452) ;
 * - en franchise, la TVA s'ajoute à la charge et une ligne de 4452 de sens contraire la porte ;
 * - dans les deux cas, achat ou avoir, la contrepartie et le montant du groupe valent le montant payé ;
 * - l'écriture d'une structure en franchise se réenregistre telle quelle ;
 * - la fiche annonce la TVA due au taux normal, à vérifier, puis le montant écrit au 4452, sans le recalculer. Elle
 *   garde la TVA de la pièce entière, au taux trouvé, à vérifier, quand une partie seulement est payée.
 *
 * Le montant payé est 180 €, la TVA due 36 € au taux normal : le tiers est neuf, aucun compte ne se
 * propose, et le taux est celui de la zone de la structure.
 *
 * Lancement : dev/test package=proof file=WritingAutoLiquidation
 */
class WritingAutoLiquidationTest extends ProofFixtureTest {

	const ACCOUNT_CHARGE = '606';

	// Le compte des semences et plants, à 5,5 % au plan
	const ACCOUNT_REDUCED = '60112';

	const AMOUNT = 180.0;
	const VAT = 36.0;

	// La devise de test de la norme ISO 4217, dont la BCE ne publie aucun cours
	const CURRENCY = 'XTS';

	// Un tiers par pièce : deux du même nom sont refusés
	private int $proofs = 0;

	public function setUp(): void {

		parent::setUp();

		$this->connectAuthor();

	}

	public function testTheFourCasesAreProposed(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setStructureHasVat($hasVat);

			foreach([self::AMOUNT, -self::AMOUNT] as $amount) {

				$case = ($hasVat ? 'assujettie' : 'franchise').', '.(($amount > 0) ? 'achat' : 'avoir');
				[$type, $typeOpposite] = ($amount > 0) ? [\journal\Operation::DEBIT, \journal\Operation::CREDIT] : [\journal\Operation::CREDIT, \journal\Operation::DEBIT];

				$proofWriting = $this->prepareJournal($this->createAutoLiquidatedProof($amount));
				$cOperationCharge = $proofWriting['cOperationCharge'];

				$this->assertEquals(WritingLib::FULL, $proofWriting['fill'], $case.', la pièce se reprend en entier');

				if($hasVat) {

					$this->assertEquals(1, $cOperationCharge->count(), $case.', une seule ligne');

					$eOperation = $cOperationCharge->first();

					$this->assertEquals(\journal\Operation::VAT_AUTO_LIQUIDATION, $eOperation['vatRule'], $case.', en TVA autoliquidée');
					$this->assertEquals($type, $eOperation['type'], $case.', dans le sens de la pièce');
					$this->assertEquals(self::AMOUNT, $eOperation['amount'], $case.', au montant payé');
					$this->assertEquals(self::AMOUNT, $eOperation['amountIncludingVAT'], $case.', que la TVA due ne grossit pas');
					$this->assertEquals(20.0, (float)$eOperation['vatRate'], $case.', au taux normal');
					$this->assertEquals(self::VAT, $eOperation['vatAmount'], $case.', pour la TVA due');

				} else {

					$this->assertEquals(2, $cOperationCharge->count(), $case.', la charge et la TVA due');

					[$eOperationCharge, $eOperationVat] = array_values($cOperationCharge->getArrayCopy());

					$this->assertEquals($type, $eOperationCharge['type'], $case.', la charge dans le sens de la pièce');
					$this->assertEquals(self::AMOUNT + self::VAT, $eOperationCharge['amount'], $case.', la charge porte la TVA, qui ne se déduit pas');
					$this->assertEquals(self::AMOUNT + self::VAT, $eOperationCharge['amountIncludingVAT'], $case.', sans TVA à part');
					$this->assertEquals(0.0, (float)$eOperationCharge['vatAmount'], $case.', aucune TVA sur la charge');

					$this->assertEquals(\account\AccountLabelLib::pad(\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS), $eOperationVat['accountLabel'], $case.', la TVA due au 4452');
					$this->assertEquals($typeOpposite, $eOperationVat['type'], $case.', en sens contraire');
					$this->assertEquals(self::VAT, $eOperationVat['amount'], $case.', pour la TVA due');
					$this->assertEquals(\journal\Operation::VAT_0, $eOperationVat['vatRule'], $case.', sans TVA');

				}

				$eOperationPayer = $proofWriting['cOperation']->first();

				$this->assertEquals($typeOpposite, $eOperationPayer['type'], $case.', la contrepartie en sens inverse');
				$this->assertEquals(self::AMOUNT, $eOperationPayer['amount'], $case.', pour le montant payé');

			}

		}

	}

	/** Une pièce qui ne dit pas l'autoliquidation garde sa reprise : la TVA lue à 0 % reste à 0 %. */
	public function testAProofWithoutTheMentionIsUnchanged(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setStructureHasVat(TRUE);

		$eProof = $this->createAutoLiquidatedProof(self::AMOUNT);
		ProofLib::update(new Proof(['id' => $eProof['id'], 'vatAutoLiquidation' => FALSE]), ['vatAutoLiquidation']);

		$cOperationCharge = $this->prepareJournal($eProof)['cOperationCharge'];

		$this->assertEquals(1, $cOperationCharge->count(), 'une ligne par taux lu');
		// Sans compte proposé, la ligne ne porte aucune règle de TVA
		$this->assertTrue(($cOperationCharge->first()['vatRule'] ?? NULL) !== \journal\Operation::VAT_AUTO_LIQUIDATION, 'sans autoliquidation');
		$this->assertEquals(0.0, (float)$cOperationCharge->first()['vatAmount'], 'et sans TVA');

	}

	/** Une pièce qui facture une TVA garde la reprise de sa TVA lue, même avec la mention. */
	public function testAProofWithAVatBilledIsNotAutoLiquidated(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setStructureHasVat(TRUE);

		$eProof = $this->createAutoLiquidatedProof(self::AMOUNT + self::VAT);
		ProofLib::update(new Proof(['id' => $eProof['id'], 'vatByRate' => [['rate' => 20, 'base' => self::AMOUNT, 'amount' => self::VAT]]]), ['vatByRate']);

		$cOperationCharge = $this->prepareJournal($eProof)['cOperationCharge'];

		$this->assertEquals(1, $cOperationCharge->count(), 'une ligne par taux lu');
		$this->assertTrue(($cOperationCharge->first()['vatRule'] ?? NULL) !== \journal\Operation::VAT_AUTO_LIQUIDATION, 'sans autoliquidation');
		$this->assertEquals(self::VAT, $cOperationCharge->first()['vatAmount'], 'avec la TVA lue');

	}

	/** Une vente qui porte la mention, la facture que la structure émet en K ou en AE, n'est pas autoliquidée. */
	public function testASaleIsNotAutoLiquidated(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setStructureHasVat($hasVat);

			$case = $hasVat ? 'assujettie' : 'franchise';

			$eProof = $this->createAutoLiquidatedProof(self::AMOUNT);
			ProofLib::update(new Proof(['id' => $eProof['id'], 'direction' => Proof::OUT]), ['direction']);

			$cOperationCharge = $this->prepareJournal($eProof)['cOperationCharge'];

			$this->assertEquals(1, $cOperationCharge->count(), $case.' : une ligne par taux lu, sans ligne de TVA due');
			// Sans compte proposé, la ligne ne porte aucune règle de TVA
			$this->assertTrue(($cOperationCharge->first()['vatRule'] ?? NULL) !== \journal\Operation::VAT_AUTO_LIQUIDATION, $case.' : sans autoliquidation');

		}

	}

	/**
	 * Avant l'écriture, la fiche annonce la TVA due au taux normal, qu'elle dit à vérifier, au signe et dans la devise de
	 * la pièce, et rien pour une pièce qui n'est pas autoliquidée.
	 */
	public function testTheDueVatIsAnnounced(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([[self::AMOUNT, self::VAT], [-self::AMOUNT, -self::VAT]] as [$amount, $vat]) {

			$eProof = $this->createAutoLiquidatedProof($amount);

			$this->assertDue([[20.0, $vat, 'EUR', TRUE]], $eProof, 'la TVA due de '.$amount.' €');

			$eProofForeign = clone $eProof;
			$eProofForeign['currency'] = 'CHF';

			$this->assertDue([[20.0, $vat, 'CHF', TRUE]], $eProofForeign, 'la TVA due de '.$amount.' francs suisses');

			$eProofWithoutAmount = clone $eProof;
			$eProofWithoutAmount['amount'] = NULL;

			$this->assertDue([], $eProofWithoutAmount, 'rien pour une pièce sans montant');

			$eProof['direction'] = Proof::OUT;

			$this->assertDue([], $eProof, 'rien pour une vente');
			$this->assertEquals(0, $this->countQueries(fn() => WritingLib::getAutoLiquidationDue($eProof)), 'une vente n\'ajoute aucune requête à la fiche');

			$eProof['direction'] = Proof::IN;
			$eProof['vatAutoLiquidation'] = FALSE;

			$this->assertDue([], $eProof, 'rien pour un achat sans la mention');
			$this->assertEquals(0, $this->countQueries(fn() => WritingLib::getAutoLiquidationDue($eProof)), 'un achat sans la mention n\'ajoute aucune requête à la fiche');

		}

	}

	/**
	 * Une fois la pièce écrite, la fiche a le montant du 4452, même quand le compte a un autre taux : le 60112 choisi dans
	 * la grille d'une structure en franchise ne recalcule pas la TVA due, et une TVA saisie à la main ne correspond à aucun
	 * taux.
	 */
	public function testTheWrittenVatIsAnnouncedAsWritten(): void {

		if($this->requireDecor() === FALSE or $this->requireReducedAccount() === FALSE) {
			return;
		}

		$eThirdPartyEmployee = $this->createThirdPartyByName('Salarié du décor de la TVA écrite');

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setStructureHasVat($hasVat);

			foreach([
				'60112 au taux du compte' => [self::ACCOUNT_REDUCED, '5.5', 9.9, 5.5],
				'60112 resté au taux normal' => [self::ACCOUNT_REDUCED, '20', self::VAT, 20.0],
				'606 dont la TVA est saisie à la main' => [self::ACCOUNT_CHARGE, '20', 37.5, NULL],
			] as $name => [$account, $vatRate, $vat, $rateExpected]) {

				foreach([self::AMOUNT, -self::AMOUNT] as $amount) {

					$case = ($hasVat ? 'assujettie' : 'franchise').', '.(($amount > 0) ? 'achat' : 'avoir').', '.$name;

					$eProof = $this->createAutoLiquidatedProof($amount);
					$this->write($eProof, $this->getCreateInput($eProof, $hasVat, $eThirdPartyEmployee, $vatRate, $vat, $account), $case);

					$this->assertDue([[$rateExpected, ($amount > 0) ? $vat : -$vat, 'EUR', FALSE]], $eProof, $case);

				}

			}

		}

	}

	/**
	 * Une pièce ventilée sur deux taux : assujettie, chaque charge a sa ligne de TVA due, et la fiche une ligne par taux. En
	 * franchise, une seule ligne de 4452 vaut pour les deux charges, et la fiche en a le montant sans taux.
	 */
	public function testAProofSplitOnTwoRates(): void {

		if($this->requireDecor() === FALSE or $this->requireReducedAccount() === FALSE) {
			return;
		}

		$eThirdPartyEmployee = $this->createThirdPartyByName('Salarié du décor ventilé');

		foreach([self::AMOUNT => 1, -self::AMOUNT => -1] as $amount => $sign) {

			$this->setStructureHasVat(TRUE);

			$eProof = $this->createAutoLiquidatedProof((float)$amount);
			[$type, $typeOpposite] = $this->getTypes($eProof);

			$this->write($eProof, $this->getLinesInput($eProof, $eThirdPartyEmployee, [
				[self::ACCOUNT_CHARGE, $type, 90.0, '20', '18', \journal\Operation::VAT_AUTO_LIQUIDATION],
				[self::ACCOUNT_REDUCED, $type, 90.0, '5.5', '4.95', \journal\Operation::VAT_AUTO_LIQUIDATION],
				[WritingLib::EMPLOYEE_CLASS, $typeOpposite, self::AMOUNT, '0', '0', NULL],
			]), 'assujettie, '.$amount.' €');

			$this->assertDue([[20.0, 18.0 * $sign, 'EUR', FALSE], [5.5, 4.95 * $sign, 'EUR', FALSE]], $eProof, 'assujettie, '.$amount.' €, une ligne par taux');

			$this->setStructureHasVat(FALSE);

			$eProof = $this->createAutoLiquidatedProof((float)$amount);

			$this->write($eProof, $this->getLinesInput($eProof, $eThirdPartyEmployee, [
				[self::ACCOUNT_CHARGE, $type, 108.0, '0', '0', NULL],
				[self::ACCOUNT_REDUCED, $type, 94.95, '0', '0', NULL],
				[\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS, $typeOpposite, 22.95, '0', '0', NULL],
				[WritingLib::EMPLOYEE_CLASS, $typeOpposite, self::AMOUNT, '0', '0', NULL],
			]), 'franchise, '.$amount.' €');

			$this->assertDue([[NULL, 22.95 * $sign, 'EUR', FALSE]], $eProof, 'franchise, '.$amount.' €, le montant du 4452 sans taux');

		}

	}

	/** Un 4452 que son inverse annule ne compte plus : la fiche revient au taux normal, à vérifier, et non au taux du compte. */
	public function testACancelledDueIsNotAnnounced(): void {

		if($this->requireDecor() === FALSE or $this->requireReducedAccount() === FALSE) {
			return;
		}

		$this->setStructureHasVat(FALSE);

		$eProof = $this->createAutoLiquidatedProof(self::AMOUNT);

		$this->write($eProof, $this->getLinesInput($eProof, $this->createThirdPartyByName('Salarié du décor annulé'), [
			[self::ACCOUNT_REDUCED, \journal\Operation::DEBIT, self::AMOUNT, '0', '0', NULL],
			[\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS, \journal\Operation::CREDIT, self::VAT, '0', '0', NULL],
			[\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS, \journal\Operation::DEBIT, self::VAT, '0', '0', NULL],
			[WritingLib::EMPLOYEE_CLASS, \journal\Operation::CREDIT, self::AMOUNT, '0', '0', NULL],
		]), 'franchise');

		$this->assertDue([[20.0, self::VAT, 'EUR', TRUE]], $eProof, 'sans TVA due écrite');

	}

	/**
	 * Un même groupe pour deux pièces : la fiche ne compte que les lignes qui nomment la sienne, même écrite « BE 1 » pour
	 * « BE-1 », et revient au taux normal pour une pièce qu'aucune ne nomme, avec un numéro ou sans.
	 */
	public function testTheLinesOfAnotherProofAreNotCounted(): void {

		if($this->requireDecor() === FALSE or $this->requireReducedAccount() === FALSE) {
			return;
		}

		$this->setStructureHasVat(TRUE);

		$eProof = $this->createAutoLiquidatedProof(self::AMOUNT);

		$this->write($eProof, $this->getLinesInput($eProof, $this->createThirdPartyByName('Salarié du décor à deux pièces'), [
			[self::ACCOUNT_REDUCED, \journal\Operation::DEBIT, self::AMOUNT, '5.5', '9.9', \journal\Operation::VAT_AUTO_LIQUIDATION, 'BE-1'],
			[self::ACCOUNT_REDUCED, \journal\Operation::DEBIT, 50.0, '5.5', '2.75', \journal\Operation::VAT_AUTO_LIQUIDATION, 'BE-2'],
			[WritingLib::EMPLOYEE_CLASS, \journal\Operation::CREDIT, 230.0, '0', '0', NULL, 'BE-1, BE-2'],
		]), 'assujettie, deux pièces');

		$this->assertDue([[20.0, self::VAT, 'EUR', TRUE]], $eProof, 'une pièce sans numéro');

		foreach(['BE-1' => [[5.5, 9.9, 'EUR', FALSE]], 'BE 1' => [[5.5, 9.9, 'EUR', FALSE]], 'BE-2' => [[5.5, 9.9, 'EUR', TRUE]], 'BE-3' => [[20.0, self::VAT, 'EUR', TRUE]]] as $number => $due) {

			$eProofNumbered = clone $eProof;
			$eProofNumbered['number'] = $number;

			$this->assertDue($due, $eProofNumbered, 'la pièce '.$number);

		}

	}

	/**
	 * La fiche donne la TVA de la pièce entière : celle des écritures quand elles font son montant, et sinon un taux à
	 * vérifier, le leur quand elles sont au-dessous et n'en ont qu'un, le taux normal dans les autres cas. Le taux réduit
	 * distingue ici le taux trouvé du taux normal. Une ligne se lit compte, montant positif au débit, numéro de pièce et
	 * rang de la charge dont elle est tirée.
	 */
	public function testTheDueVatIsTheOneOfTheWholeProof(): void {

		if($this->requireDecor() === FALSE or $this->requireReducedAccount() === FALSE) {
			return;
		}

		$accounting = \financialYear\FinancialYear::ACCOUNTING;
		$cashReceipts = \financialYear\FinancialYear::CASH_RECEIPTS;

		$paid = [[self::ACCOUNT_REDUCED, 189.9], ['4452', -9.9], ['512', -180.0]];
		$rejected = [[self::ACCOUNT_REDUCED, -189.9], ['4452', 9.9], ['512', 180.0]];
		$partial = [['606', 120.0], ['4452', -20.0], ['512', -100.0]];
		$reduced = [[self::ACCOUNT_REDUCED, 180.0], ['512', -180.0]];

		$toCheck = [[20.0, self::VAT, 'EUR', TRUE]];
		$written = [[20.0, self::VAT, 'EUR', FALSE]];
		$writtenReduced = [[5.5, 9.9, 'EUR', FALSE]];
		$partialReduced = [[5.5, 9.9, 'EUR', TRUE]];

		$cases = [
			'redevable, une TVA déduite ordinaire et pas de 4452' => [$accounting, TRUE, 180.0, [[['606', 150.0], ['44566', 30.0], ['512', -180.0]]], $toCheck],
			'franchise en comptabilité, pas de 4452' => [$accounting, FALSE, 180.0, [$reduced], $toCheck],
			'redevable au livre, pas de 4452' => [$cashReceipts, TRUE, 180.0, [$reduced], $toCheck],
			'franchise au livre' => [$cashReceipts, FALSE, 180.0, [$reduced], $writtenReduced],
			'franchise au livre, un compte sans taux à côté' => [$cashReceipts, FALSE, 180.0, [[[self::ACCOUNT_REDUCED, 100.0], ['616', 80.0], ['512', -180.0]]], [[5.5, 5.5, 'EUR', FALSE], [20.0, 16.0, 'EUR', TRUE]]],
			'franchise au livre, la moitié de la pièce payée' => [$cashReceipts, FALSE, 360.0, [$reduced], [[5.5, 19.8, 'EUR', TRUE]]],
			'franchise au livre, la moitié payée sur un compte sans taux' => [$cashReceipts, FALSE, 360.0, [[['616', 180.0], ['512', -180.0]]], [[20.0, 72.0, 'EUR', TRUE]]],
			'franchise au livre, 100 € payés et des frais bancaires' => [$cashReceipts, FALSE, 180.0, [[[self::ACCOUNT_REDUCED, 100.0], ['627', 15.0], ['512', -115.0]]], $toCheck],
			'franchise au livre, des frais bancaires en plus' => [$cashReceipts, FALSE, 180.0, [[[self::ACCOUNT_REDUCED, 180.0], ['627', 15.0], ['512', -195.0]]], $toCheck],
			'franchise, 100 € payés' => [$accounting, FALSE, 180.0, [$partial], $toCheck],
			'franchise, 100 € payés au taux réduit' => [$accounting, FALSE, 180.0, [[[self::ACCOUNT_REDUCED, 105.5], ['4452', -5.5], ['512', -100.0]]], $partialReduced],
			'franchise, 100 € payés puis le solde' => [$accounting, FALSE, 180.0, [$partial, [['606', 96.0], ['4452', -16.0], ['512', -80.0]]], $written],
			'redevable, 100 € payés' => [$accounting, TRUE, 180.0, [[['606', 100.0], ['445662', 20.0, NULL, 0], ['4452', -20.0, NULL, 0], ['512', -100.0]]], $toCheck],
			'redevable, 100 € payés au taux réduit' => [$accounting, TRUE, 180.0, [[[self::ACCOUNT_REDUCED, 100.0], ['445662', 5.5, NULL, 0], ['4452', -5.5, NULL, 0], ['512', -100.0]]], $partialReduced],
			'un avoir rendu en partie' => [$accounting, FALSE, -180.0, [[['606', -120.0], ['4452', 20.0], ['512', 100.0]]], [[20.0, -self::VAT, 'EUR', TRUE]]],
			'un avoir au taux réduit rendu en partie' => [$accounting, FALSE, -180.0, [[[self::ACCOUNT_REDUCED, -105.5], ['4452', 5.5], ['512', 100.0]]], [[5.5, -9.9, 'EUR', TRUE]]],
			'100 € payés, à deux taux' => [$accounting, TRUE, 180.0, [[
				[self::ACCOUNT_REDUCED, 50.0], ['445662', 2.75, NULL, 0], ['4452', -2.75, NULL, 0],
				['606', 50.0], ['445662', 10.0, NULL, 3], ['4452', -10.0, NULL, 3],
				['512', -100.0],
			]], $toCheck],
			'100 € payés, une TVA saisie à la main' => [$accounting, FALSE, 180.0, [[['606', 118.5], ['4452', -18.5], ['512', -100.0]]], $toCheck],
			'100 € payés, et 50 € d\'une autre pièce' => [$accounting, FALSE, 180.0, [[[self::ACCOUNT_REDUCED, 158.25], ['4452', -8.25], ['512', -150.0]]], $partialReduced],
			'une facture et son avoir payés ensemble' => [$accounting, FALSE, 180.0, [[[self::ACCOUNT_REDUCED, 189.9], ['4452', -9.9], [self::ACCOUNT_REDUCED, -42.2], ['4452', 2.2], ['512', -140.0]]], $partialReduced],
			'un paiement de plusieurs pièces' => [$accounting, FALSE, 180.0, [[[self::ACCOUNT_REDUCED, 242.65], ['4452', -12.65], ['512', -230.0]]], $toCheck],
			'un remboursement de plusieurs avoirs' => [$accounting, FALSE, -180.0, [[[self::ACCOUNT_REDUCED, -242.65], ['4452', 12.65], ['512', 230.0]]], [[20.0, -self::VAT, 'EUR', TRUE]]],
			'une autre charge, sans TVA due, dans le groupe' => [$accounting, TRUE, 180.0, [[[self::ACCOUNT_REDUCED, 180.0], ['445662', 9.9, NULL, 0], ['4452', -9.9, NULL, 0], ['616', 50.0], ['512', -230.0]]], $toCheck],
			'la pièce écrite deux fois' => [$accounting, FALSE, 180.0, [$paid, $paid], $toCheck],
			'des écritures du sens contraire' => [$accounting, FALSE, 180.0, [[[self::ACCOUNT_REDUCED, -105.5], ['4452', 5.5], ['512', 100.0]]], $toCheck],
			'un virement écrit puis rejeté' => [$accounting, FALSE, 180.0, [$paid, $rejected], $toCheck],
			'un virement écrit au livre puis rejeté' => [$cashReceipts, FALSE, 180.0, [$reduced, [[self::ACCOUNT_REDUCED, -180.0], ['512', 180.0]]], $toCheck],
			'un virement rejeté puis refait' => [$accounting, FALSE, 180.0, [$paid, $rejected, $paid], $writtenReduced],
			'une charge et son inverse à côté d\'une autre' => [$accounting, TRUE, 100.0, [[
				['606', 80.0], ['445662', 16.0, NULL, 0], ['4452', -16.0, NULL, 0],
				['606', -80.0], ['445662', -16.0, NULL, 3], ['4452', 16.0, NULL, 3],
				[self::ACCOUNT_REDUCED, 100.0], ['445662', 5.5, NULL, 6], ['4452', -5.5, NULL, 6],
				['512', -100.0],
			]], [[5.5, 5.5, 'EUR', FALSE]]],
			'une reprise de FEC, sans lien entre la charge et sa TVA' => [$accounting, TRUE, 180.0, [[['606', 180.0], ['445662', 36.0], ['4452', -36.0], ['512', -180.0]]], $written],
			'une TVA à 10 % au demi-centime, que l\'addition des écritures fait passer sous son arrondi' => [$accounting, FALSE, 117.05, [[['606', 128.76], ['4452', -11.71], ['512', -117.05]]], [[10.0, 11.71, 'EUR', FALSE]]],
			'un groupe qui nomme une autre pièce' => [$accounting, FALSE, 180.0, [[[self::ACCOUNT_REDUCED, 105.5, 'BE-9'], ['4452', -5.5, 'BE-9'], ['512', -100.0, 'BE-9']]], $toCheck],
		];

		foreach($cases as $case => [$accountingMode, $hasVat, $amount, $groups, $due]) {

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat, \financialYear\FinancialYear::CASH);

			$eProof = $this->createAutoLiquidatedProof($amount);

			foreach($groups as $lines) {
				$this->attachGroup($eProof, $lines);
			}

			$this->assertDue($due, $this->reload($eProof), $case);

		}

	}

	/** Un groupe constaté par la clôture, son extourne ou une charge constatée d'avance ne disent rien de la TVA de la pièce. */
	public function testAClosingGroupIsNotTaken(): void {

		if($this->requireDecor() === FALSE or $this->requireReducedAccount() === FALSE) {
			return;
		}

		$this->setStructureHasVat(TRUE);

		$accrual = \journal\JournalSetting::HASH_LETTER_ACCRUAL;

		foreach([
			'une écriture saisie' => [\journal\JournalSetting::HASH_LETTER_WRITE, [[5.5, 9.9, 'EUR', TRUE]]],
			'une dette constatée à la clôture' => [$accrual, [[20.0, self::VAT, 'EUR', TRUE]]],
			'son extourne à l\'ouverture' => [$accrual.\journal\JournalSetting::HASH_LETTER_RETAINED, [[20.0, self::VAT, 'EUR', TRUE]]],
			'une charge constatée d\'avance' => [\journal\JournalSetting::HASH_LETTER_DEFERRAL, [[20.0, self::VAT, 'EUR', TRUE]]],
		] as $case => [$letter, $due]) {

			$eProof = $this->createAutoLiquidatedProof(self::AMOUNT);

			$this->attachGroup($eProof, [[self::ACCOUNT_REDUCED, 100.0], ['445662', 5.5, NULL, 0], ['4452', -5.5, NULL, 0], ['408', -100.0]], $letter);

			$this->assertDue($due, $this->reload($eProof), $case);

		}

	}

	/**
	 * Une pièce en devise se compare en euros, au cours de sa date : le 4452 est repris, en euros, quand les 180 € écrits
	 * font la pièce. Le taux est à vérifier, dans la devise, quand ils sont au-dessous, et c'est le taux normal quand ils la
	 * dépassent ou qu'aucun cours n'est publié.
	 */
	public function testACurrencyIsComparedInEuros(): void {

		if($this->requireDecor() === FALSE or $this->requireReducedAccount() === FALSE) {
			return;
		}

		$this->setStructureHasVat(FALSE);

		$report = \company\ExchangeRateLib::getReport();
		\company\ExchangeRateLib::save([
			['currency' => self::CURRENCY, 'date' => '2026-01-05', 'rate' => '0.9000'],
			['currency' => self::CURRENCY, 'date' => '2026-01-06', 'rate' => '1.2500'],
			['currency' => self::CURRENCY, 'date' => '2026-01-07', 'rate' => '1.0000'],
		], $report);

		$eProof = $this->createAutoLiquidatedProof(self::AMOUNT);
		$this->attachGroup($eProof, [[self::ACCOUNT_REDUCED, 189.9], ['4452', -9.9], ['512', -180.0]]);
		$eProof = $this->reload($eProof);

		foreach([
			'2026-01-07' => ['la pièce vaut 180 €', [[5.5, 9.9, 'EUR', FALSE]]],
			'2026-01-05' => ['la pièce vaut 200 €', [[5.5, 9.9, self::CURRENCY, TRUE]]],
			'2026-01-06' => ['la pièce vaut 144 €', [[20.0, self::VAT, self::CURRENCY, TRUE]]],
			'2026-01-02' => ['aucun cours publié', [[20.0, self::VAT, self::CURRENCY, TRUE]]],
		] as $date => [$case, $due]) {

			$eProofForeign = clone $eProof;
			$eProofForeign['currency'] = self::CURRENCY;
			$eProofForeign['date'] = $date;

			$this->assertDue($due, $eProofForeign, $case);

		}

	}

	public function testTheFourCasesAreWritten(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eThirdPartyEmployee = $this->createThirdPartyByName('Salarié du décor autoliquidé');

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setStructureHasVat($hasVat);

			foreach([self::AMOUNT, -self::AMOUNT] as $amount) {

				$case = ($hasVat ? 'assujettie' : 'franchise').', '.(($amount > 0) ? 'achat' : 'avoir');

				$eProof = $this->createAutoLiquidatedProof($amount);
				$action = $this->runPage('doCreate', 'POST', $this->getCreateInput($eProof, $hasVat, $eThirdPartyEmployee));

				$this->assertTrue($action instanceof \RedirectAction, $case.', l\'écriture s\'enregistre');

				$hash = Operation::model()
					->select(['hash'])
					->whereProof($eProof)
					->get()['hash'];

				$lines = $this->getLines($hash);

				[$charge, $payer] = ($amount > 0) ? ['D', 'C'] : ['C', 'D'];

				$expected = $hasVat
					? [
						['606', $charge, self::AMOUNT],
						['445662', $charge, self::VAT],
						['4452', $payer, self::VAT],
						['421', $payer, self::AMOUNT],
					]
					: [
						['606', $charge, self::AMOUNT + self::VAT],
						['4452', $payer, self::VAT],
						['421', $payer, self::AMOUNT],
					];

				$this->assertEquals($this->sortLines($expected), $this->sortLines($lines), $case.', les lignes écrites');
				$this->assertDue([[20.0, ($amount > 0) ? self::VAT : -self::VAT, 'EUR', FALSE]], $eProof, $case.', la fiche annonce le 4452');
				$this->assertEquals(self::AMOUNT, $this->getGroupAmount($hash), $case.', le groupe vaut le montant payé');
				$this->assertEquals([], CoverageLib::getPartialByHashes([$hash]), $case.', que la pièce couvre en entier');

				$eOperationBearer = $this->getBearer($hash);

				$this->assertTrue($eOperationBearer['isBearer'], $case.', contrôle : la charge porte le groupe');
				$this->assertEquals(NULL, $eOperationBearer['coverage'], $case.', et le livre journal la dit couverte en entier');

			}

		}

	}

	/**
	 * À l'engagement, une structure en franchise enregistre la facture proposée au compte de son fournisseur, la TVA due
	 * comprise dans la charge : 606 pour 2 400 €, 4452 pour 400 €, et la fiche dit les 400 €.
	 */
	public function testAnUnpaidInvoiceIsWrittenInFranchise(): void {

		$supplier = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS;

		if($this->requireDecor() === FALSE or $this->requireAccount($supplier) === FALSE) {
			return;
		}

		$this->setAccountingType(\financialYear\FinancialYear::ACCRUAL);
		$this->setStructureHasVat(FALSE);

		foreach([2000.0, -2000.0] as $amount) {

			$case = ($amount > 0) ? 'achat' : 'avoir';
			[$charge, $payer] = ($amount > 0) ? ['D', 'C'] : ['C', 'D'];

			$eProof = $this->createAutoLiquidatedProof($amount);
			$proofWriting = $this->prepareJournal($eProof);

			$this->assertEquals([TRUE, $supplier], [$proofWriting['accrual'], $proofWriting['payer']], $case.', contrôle du décor : à l\'engagement, la facture est due à son fournisseur');

			// La grille telle que la proposition la remplit : la personne ne choisit que le compte d'achat, laissé vide
			$input = $this->getLinesInput($eProof, new \thirdParty\ThirdParty(), $proofWriting['cOperation']->makeArray(fn(\journal\Operation $eOperation) => [
				$eOperation['accountNumber'] ?? self::ACCOUNT_CHARGE, $eOperation['type'], $eOperation['amount'], '0', '0', NULL
			]));
			$input['paidBy'] = $supplier;
			$input['thirdParty'][0] = (string)$eProof['thirdParty']['id'];

			$this->write($eProof, $input, $case);

			$hash = Operation::model()
				->select(['hash'])
				->whereProof($eProof)
				->get()['hash'];

			$this->assertEquals($this->sortLines([['606', $charge, 2400.0], ['4452', $payer, 400.0], ['401', $payer, 2000.0]]), $this->sortLines($this->getLines($hash)), $case.', les lignes écrites');
			$this->assertDue([[20.0, ($amount > 0) ? 400.0 : -400.0, 'EUR', FALSE]], $eProof, $case);

		}

	}

	/**
	 * Le taux proposé n'est qu'une proposition : une graine achetée à l'étranger peut relever d'un taux
	 * réduit, et la grille l'écrit à 5,5 % dans les deux régimes.
	 */
	public function testTheProposedRateIsCorrected(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eThirdPartyEmployee = $this->createThirdPartyByName('Salarié du décor au taux réduit');
		$vat = round(self::AMOUNT * 5.5 / 100, 2);

		foreach([TRUE, FALSE] as $hasVat) {

			$case = $hasVat ? 'assujettie' : 'franchise';

			$this->setStructureHasVat($hasVat);

			$eProof = $this->createAutoLiquidatedProof(self::AMOUNT);
			$action = $this->runPage('doCreate', 'POST', $this->getCreateInput($eProof, $hasVat, $eThirdPartyEmployee, '5.5', $vat));

			$this->assertTrue($action instanceof \RedirectAction, $case.', l\'écriture au taux réduit s\'enregistre');

			$hash = Operation::model()
				->select(['hash'])
				->whereProof($eProof)
				->get()['hash'];

			$expected = $hasVat
				? [
					['606', 'D', self::AMOUNT],
					['445662', 'D', $vat],
					['4452', 'C', $vat],
					['421', 'C', self::AMOUNT],
				]
				: [
					['606', 'D', self::AMOUNT + $vat],
					['4452', 'C', $vat],
					['421', 'C', self::AMOUNT],
				];

			$this->assertEquals($this->sortLines($expected), $this->sortLines($this->getLines($hash)), $case.', les lignes écrites au taux corrigé');
			$this->assertDue([[5.5, $vat, 'EUR', FALSE]], $eProof, $case.', la fiche suit le taux corrigé');

		}

	}

	/** Le groupe d'une pièce autoliquidée se propose à une pièce du montant payé. */
	public function testTheGroupIsACandidateForTheAmountPaid(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eThirdPartyEmployee = $this->createThirdPartyByName('Salarié du décor candidat');

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setStructureHasVat($hasVat);

			$eProof = $this->createAutoLiquidatedProof(self::AMOUNT);
			$input = $this->getCreateInput($eProof, $hasVat, $eThirdPartyEmployee);
			unset($input['proof'], $input['paidBy']);

			$_POST = $input;
			$cOperation = \journal\OperationLib::prepareOperations(\structure\Structure::getConnected(), $input);
			$_POST = [];

			$this->assertTrue($cOperation->notEmpty(), ($hasVat ? 'assujettie' : 'franchise').', l\'écriture sans justificatif s\'enregistre');

			$hash = $cOperation->first()['hash'];

			$cOperationCandidate = OperationLib::getSuggestionCandidates([self::AMOUNT], [$this->getFinancialYear()['id']]);

			$this->assertTrue($cOperationCandidate->offsetExists($hash), ($hasVat ? 'assujettie' : 'franchise').', le groupe se propose pour 180 €');
			$this->assertEquals(self::AMOUNT, $cOperationCandidate->offsetExists($hash) ? $cOperationCandidate[$hash]['amount'] : NULL, ($hasVat ? 'assujettie' : 'franchise').', à ce montant');

		}

	}

	/**
	 * L'écriture d'une structure en franchise rouverte et enregistrée sans changement garde ses trois
	 * lignes : la charge, la TVA due et la contrepartie, sans ligne de TVA tirée.
	 */
	public function testTheFranchiseEntryIsSavedAgain(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setStructureHasVat(FALSE);

		$eProof = $this->createAutoLiquidatedProof(self::AMOUNT);
		$action = $this->runPage('doCreate', 'POST', $this->getCreateInput($eProof, FALSE, $this->createThirdPartyByName('Salarié du décor réenregistré')));

		$this->assertTrue($action instanceof \RedirectAction, 'l\'écriture s\'enregistre');

		$hash = Operation::model()
			->select(['hash'])
			->whereProof($eProof)
			->get()['hash'];

		$linesBefore = $this->getLines($hash);

		$cOperation = \journal\Operation::model()
			->select(\journal\Operation::getSelection())
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$input = [
			'hash' => $hash,
			'financialYear' => $this->getFinancialYear()['id'],
			'journalCode' => $cOperation->first()['journalCode']['id'],
		];

		$index = 0;

		foreach($cOperation as $eOperation) {

			$input['id'][$index] = $eOperation['id'];
			$input['date'][$index] = $eOperation['date'];
			$input['accountNumber'][$index] = $eOperation['accountNumber'] ?? rtrim($eOperation['accountLabel'], '0');
			$input['accountLabel'][$index] = $eOperation['accountLabel'];
			$input['description'][$index] = $eOperation['description'];
			$input['document'][$index] = $eOperation['document'] ?? '';
			$input['thirdParty'][$index] = $eOperation['thirdParty']->empty() ? '' : (string)$eOperation['thirdParty']['id'];
			$input['type'][$index] = $eOperation['type'];
			$input['amount'][$index] = (string)$eOperation['amount'];
			$input['vatRate'][$index] = '0';
			$input['vatValue'][$index] = '0';

			$index++;

		}

		$_POST = $input;
		$cOperationUpdated = \journal\OperationLib::prepareOperations(\structure\Structure::getConnected(), $input, 'update');
		$_POST = [];

		$this->assertTrue($cOperationUpdated->notEmpty(), 'l\'écriture se réenregistre');
		$this->assertEquals($linesBefore, $this->getLines($hash), 'avec les mêmes lignes');
		$this->assertEquals(self::AMOUNT, $this->getGroupAmount($hash), 'et le même montant de groupe');

	}

	private function requireDecor(): bool {

		$eStructure = \structure\Structure::getConnected();

		return (
			$this->requireAccount(self::ACCOUNT_CHARGE) and
			$this->requireAccount(WritingLib::EMPLOYEE_CLASS) and
			$this->requireAccount(\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS) and
			$this->assertFalse($this->getFinancialYear()->isCashReceipts(), 'l\'exercice du décor n\'est pas au livre des recettes') and
			$this->assertEquals(20.0, (float)\product\ProductSetting::getVatRates($eStructure)[\product\ProductSetting::getStandardVat($eStructure)], 'la structure '.static::STRUCTURE.' a le taux normal de la métropole')
		);

	}

	private function requireReducedAccount(): bool {

		return (
			$this->requireAccount(self::ACCOUNT_REDUCED) and
			$this->assertDecorPresent(\journal\PatternLine::getAccountVatRate(self::ACCOUNT_REDUCED) === 5.5, 'le compte '.self::ACCOUNT_REDUCED.' à 5,5 %')
		);

	}

	/**
	 * La TVA due que la fiche annonce, relue en base.
	 *
	 * @param list<array{0: ?float, 1: float, 2: string, 3: bool}> $expected Le taux, le montant, la devise et si le taux est à vérifier
	 */
	private function assertDue(array $expected, Proof $eProof, string $message): void {

		$this->assertEquals($expected, array_map(fn(array $due) => [$due['rate'], $due['amount'], $due['currency'], $due['isRateToCheck']], WritingLib::getAutoLiquidationDue($eProof)), $message.' : la TVA due de la fiche');

	}

	/**
	 * Un groupe d'écritures rattaché à la pièce. Sans OperationLib ni build() : la clôture, la reprise d'un FEC et une
	 * correction écrivent des groupes que la grille refuserait, et le cas n'éprouve que ce que la fiche en lit.
	 *
	 * @param array[] $lines Le compte, le montant, positif au débit, et, s'il y en a, le numéro de pièce et le rang de la charge dont la ligne est tirée
	 */
	private function attachGroup(Proof $eProof, array $lines, string $letter = \journal\JournalSetting::HASH_LETTER_WRITE): void {

		$hash = \journal\OperationLib::generateHash($letter);
		$date = $this->getFinancialYear()['startDate'];
		$cOperation = new \Collection();

		foreach($lines as $line) {

			[$class, $amount] = $line;
			$linked = $line[3] ?? NULL;

			$eOperation = new \journal\Operation([
				'financialYear' => $this->getFinancialYear(),
				'journalCode' => $this->getJournalCode(-self::AMOUNT),
				'hash' => $hash,
				'operation' => ($linked === NULL) ? new \journal\Operation() : $cOperation[$linked],
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => $date,
				'occurredAt' => $date,
				'description' => 'Prestation autoliquidée du décor',
				'document' => $line[2] ?? NULL,
				'amount' => abs($amount),
				'type' => ($amount > 0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
			]);

			\journal\Operation::model()->insert($eOperation);
			$cOperation[] = $eOperation;

		}

		$this->assertTrue($this->attachOperation($eProof, $hash)->ok(), 'contrôle du décor : le groupe est rattaché à la pièce');

	}

	/** La grille postée par la saisie d'une pièce, qui doit s'enregistrer. */
	private function write(Proof $eProof, array $input, string $case): void {

		$action = $this->runPage('doCreate', 'POST', $input);

		$this->assertTrue($action instanceof \RedirectAction, $case.', l\'écriture s\'enregistre');
		$this->assertTrue(Operation::model()->whereProof($eProof)->exists(), $case.', et la pièce y est rattachée');

	}

	/** L'assujettissement de la structure, sans historique, relu par la structure connectée. */
	private function prepareJournal(Proof $eProof): array {
		return WritingLib::prepareJournal(WritingLib::getProof($eProof['id']), $this->getFinancialYear());
	}

	/**
	 * Une facture autoliquidée de 180 €, achat ou avoir selon le signe, telle que la lecture la laisse :
	 * aucune TVA facturée, la mention posée, par `ProofLib::update()` comme `ReadLib::write()` l'écrit.
	 */
	private function createAutoLiquidatedProof(float $amount): Proof {

		$eProof = $this->depositOk();
		$eProof['reading'] = Proof::READ;
		$eProof['date'] = $this->getFinancialYear()['startDate'];
		$eProof['nature'] = ($amount < 0) ? Proof::CREDIT_NOTE : Proof::INVOICE;
		$eProof['amount'] = $amount;
		$eProof['vatByRate'] = [['rate' => 0, 'base' => $amount, 'amount' => 0]];
		$eProof['vatAutoLiquidation'] = TRUE;
		$eProof['currency'] = 'EUR';
		$eProof['thirdParty'] = $this->createThirdPartyByName('Fournisseur autoliquidé '.(++$this->proofs));

		ProofLib::update($eProof, ['reading', 'date', 'nature', 'amount', 'vatByRate', 'vatAutoLiquidation', 'currency', 'thirdParty']);

		return $this->reload($eProof);

	}

	/** La grille telle que la saisie la poste depuis la proposition, la contrepartie au 421. */
	private function getCreateInput(Proof $eProof, bool $hasVat, \thirdParty\ThirdParty $eThirdPartyEmployee, string $vatRate = '20', float $vat = self::VAT, string $account = self::ACCOUNT_CHARGE): array {

		[$type, $typeOpposite] = $this->getTypes($eProof);

		$lines = $hasVat
			? [
				[$account, $type, self::AMOUNT, $vatRate, (string)$vat, \journal\Operation::VAT_AUTO_LIQUIDATION],
				[WritingLib::EMPLOYEE_CLASS, $typeOpposite, self::AMOUNT, '0', '0', NULL],
			]
			: [
				[$account, $type, self::AMOUNT + $vat, '0', '0', NULL],
				[\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS, $typeOpposite, $vat, '0', '0', NULL],
				[WritingLib::EMPLOYEE_CLASS, $typeOpposite, self::AMOUNT, '0', '0', NULL],
			];

		return $this->getLinesInput($eProof, $eThirdPartyEmployee, $lines);

	}

	/** Le sens d'une charge de la pièce et le sens opposé. */
	private function getTypes(Proof $eProof): array {
		return ($eProof['amount'] > 0) ? [\journal\Operation::DEBIT, \journal\Operation::CREDIT] : [\journal\Operation::CREDIT, \journal\Operation::DEBIT];
	}

	/** @param array[] $lines Le compte, le sens, le montant, le taux, la TVA, la règle de TVA et, s'il y en a un, le numéro de pièce */
	private function getLinesInput(Proof $eProof, \thirdParty\ThirdParty $eThirdPartyEmployee, array $lines): array {

		$date = $this->getFinancialYear()['startDate'];

		$input = [
			'proof' => (string)$eProof['id'],
			'paidBy' => WritingLib::EMPLOYEE_CLASS,
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'journalCode' => (string)$this->getJournalCode(-self::AMOUNT)['id'],
		];

		foreach($lines as $index => $line) {

			[$class, $lineType, $amount, $vatRate, $vatValue, $vatRule] = $line;

			$input['date'][$index] = $date;
			$input['accountNumber'][$index] = $class;
			$input['accountLabel'][$index] = \account\AccountLabelLib::pad($class);
			$input['description'][$index] = 'Prestation autoliquidée du décor';
			$input['document'][$index] = $line[6] ?? '';
			$input['thirdParty'][$index] = ($class === WritingLib::EMPLOYEE_CLASS) ? (string)$eThirdPartyEmployee['id'] : '';
			$input['type'][$index] = $lineType;
			$input['amount'][$index] = (string)$amount;
			$input['vatRate'][$index] = $vatRate;
			$input['vatValue'][$index] = $vatValue;

			if($vatRule !== NULL) {
				$input['vatRule'][$index] = $vatRule;
			}

		}

		return $input;

	}

	/** @return array[] Chaque ligne du groupe : son compte sans les zéros de fin, son sens et son montant. */
	private function getLines(string $hash): array {

		return \journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => [
				rtrim($eOperation['accountLabel'], '0'),
				($eOperation['type'] === \journal\Operation::DEBIT) ? 'D' : 'C',
				(float)$eOperation['amount'],
			]);

	}

	private function sortLines(array $lines): array {

		usort($lines, fn(array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

		return $lines;

	}

	/** La ligne porteuse du groupe, telle que le livre journal la remplit (`OperationLib::fillOperations()`). */
	private function getBearer(string $hash): \journal\Operation {

		$cOperation = \journal\Operation::model()
			->select(\journal\Operation::getSelection())
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->getCollection();

		OperationLib::fillOperations($cOperation);

		return $cOperation->first();

	}

	private function getGroupAmount(string $hash): float {

		return new \journal\OperationModel()
			->select(['amount' => new \Sql(OperationLib::getGroupAmountSql(), 'float')])
			->whereHash($hash)
			->get()['amount'];

	}

}
?>
