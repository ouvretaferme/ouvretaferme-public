<?php
namespace financialYear;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le point de clôture « Autoconsommation » (`ClosingSelfConsumptionLib`), sur F2 (décor de
 * `SelfConsumptionFixtureTest`) : le relevé des ventes par client, les valeurs enregistrées d'un geste et leurs
 * écritures, la TVA à rendre, et la cause du livre des recettes.
 *
 * Les ventes du relevé sont celles du client en autoconsommation, livrées dans l'exercice, dont ni la pièce ni un
 * règlement n'est entré au produit. L'import de leurs règlements ne crédite que la contrepartie de
 * l'autoconsommation. Les montants attendus sont calculés à la main dans chaque cas.
 *
 * Lancement : dev/test package=financialYear file=ClosingSelfConsumption
 */
class ClosingSelfConsumptionTest extends SelfConsumptionFixtureTest {

	use \structure\PageReplayFixture;

	/** La contrepartie de l'autoconsommation, selon la forme juridique et le compte que désigne la fiche du client. */
	const COUNTERPARTS = [
		'108' => [\structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL, NULL],
		'45511' => [self::LEGAL_CATEGORY_COMPANY, '45511'],
	];

	public function tearDown(): void {

		parent::tearDown();

		// Le compte des cagnottes posé dans la transaction resterait en mémoire après son annulation
		\selling\ConfigurationLib::forget($this->eStructure);

	}

	/**
	 * Exploitant individuel, une vente de 1 000,00 HT : la valeur de 1 000,00 donne 108 D / 73 C, au livre des
	 * recettes comme au réel (R17). La TVA à rendre est due s'il est assujetti, et le point n'est complet
	 * qu'avec elle.
	 */
	public function testIndividualValue(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::label($accountingMode, $hasVat);
			$vatRate = $hasVat ? 5.5 : 0.0;
			$isAccounting = ($accountingMode === FinancialYear::ACCOUNTING);

			$this->setRegime($accountingMode, $hasVat, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$eCustomer = $this->createCustomer('Exploitant', NULL);
			$this->createSale($eCustomer, 1000.0, $vatRate, '2026-06-15');

			$data = $this->getData();
			$index = ClosingSelfConsumptionLib::getIndex($eCustomer, $vatRate, '2026-12-31');

			$this->assertEquals([$index], array_keys($data['rows']), $label.', une ligne pour le client et son taux');
			$this->assertEquals(1, $data['rows'][$index]['sales'], $label.', une vente');
			$this->assertEquals(1000.0, $data['rows'][$index]['amountExcludingVat'], $label.', son total hors taxe');
			$this->assertFalse($data['isValueComplete'], $label.', la valeur manque');
			$this->assertFalse($data['isComplete'], $label.', le point est à faire');

			$fw = new \FailWatch();
			$this->save($data, ['value' => [$index => '1000']]);
			$this->assertTrue($fw->ok(), $label.', aucun refus, lu : '.json_encode($fw->get()));

			$data = $this->getData();
			$eSelfConsumption = $data['rows'][$index]['eSelfConsumption'];

			$this->assertEquals(1000.0, $eSelfConsumption['value'], $label.', la valeur est enregistrée');
			$this->assertEquals([
				['108', \journal\Operation::DEBIT, 1000.0],
				['73', \journal\Operation::CREDIT, 1000.0],
			], $this->readGroup($eSelfConsumption['hash']), $label.', 108 D / 73 C, au livre comme au réel (R17)');
			$this->assertTrue($data['isValueComplete'], $label.', la valeur est dite');
			$this->assertTrue($data['isWritten'], $label.', les écritures sont passées');
			$this->assertEquals($hasVat, $data['reversal']['isDue'], $label.', la TVA à rendre est due si la structure est assujettie');
			$this->assertEquals($hasVat === FALSE, $data['isComplete'], $label.', complet sans TVA à rendre');

			if($isAccounting) {
				$this->assertEquals($hasVat ? ClosingLib::STATUS_INFO : ClosingLib::STATUS_OK, ClosingSelfConsumptionLib::getCheck($data)['status'], $label.', le statut du point');
			}

			// Une valeur vidée perd sa ligne et son groupe
			$this->save($data, ['value' => [$index => '']]);

			$data = $this->getData();

			$this->assertTrue($data['rows'][$index]['eSelfConsumption']->empty(), $label.', la valeur vidée est retirée');
			$this->assertEquals([], $this->readGroup($eSelfConsumption['hash']), $label.', et son groupe');

			$this->forgetSales();

		});

	}

	/**
	 * Société, deux ventes au même client : 1 000,00 à 20 % et 333,33 à 5,5 %, deux lignes. Assujettie au réel,
	 * 1 000,00 × 20 % = 200,00 et 333,33 × 5,5 % = 18,333 15 → 18,33, débit 1 200,00 et 351,66 au compte courant ;
	 * non assujettie, les deux ventes sont sans TVA, une ligne de 1 333,33 et aucun 4457. Aucune TVA à rendre en
	 * société (R18).
	 */
	public function testCompanyTwoRates(): void {

		$this->openAssociateAccount('45511');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::label($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat, self::LEGAL_CATEGORY_COMPANY);

			$eCustomer = $this->createCustomer('Associé', '45511');
			$this->createSale($eCustomer, 1000.0, 20.0, '2026-03-10');
			$this->createSale($eCustomer, 333.33, 5.5, '2026-04-10');

			$data = $this->getData();
			$indexTwenty = ClosingSelfConsumptionLib::getIndex($eCustomer, 20.0, '2026-12-31');
			$indexFive = ClosingSelfConsumptionLib::getIndex($eCustomer, 5.5, '2026-12-31');
			$indexZero = ClosingSelfConsumptionLib::getIndex($eCustomer, 0.0, '2026-12-31');

			// Au livre comme au réel (R17)
			if($hasVat) {
				$values = [$indexFive => '333.33', $indexTwenty => '1000'];
				$expected = [
					$indexFive => [
						['45511', \journal\Operation::DEBIT, 351.66],
						['73', \journal\Operation::CREDIT, 333.33],
						['44571', \journal\Operation::CREDIT, 18.33],
					],
					$indexTwenty => [
						['45511', \journal\Operation::DEBIT, 1200.0],
						['73', \journal\Operation::CREDIT, 1000.0],
						['44571', \journal\Operation::CREDIT, 200.0],
					],
				];
			} else {
				$values = [$indexZero => '1333.33'];
				$expected = [
					$indexZero => [
						['45511', \journal\Operation::DEBIT, 1333.33],
						['73', \journal\Operation::CREDIT, 1333.33],
					],
				];
			}

			$this->assertEquals(array_keys($expected), array_keys($data['rows']), $label.', une ligne par taux');

			$this->save($data, ['value' => $values]);

			$data = $this->getData();

			$this->assertEquals($expected, array_map(fn(array $row) => $this->readGroup($row['eSelfConsumption']['hash']), $data['rows']), $label.', l\'écriture de chaque ligne');

			$this->assertFalse($data['reversal']['isDue'], $label.', aucune TVA à rendre en société');
			$this->assertTrue($data['isComplete'], $label.', le point est complet');

			$fw = new \FailWatch();
			$this->saveReversal($data, ['amount' => '10']);
			$this->assertTrue($fw->has('SelfConsumptionReversal::notDue'), $label.', une TVA à rendre est refusée');

			$this->save($data, ['value' => []]);

			$this->forgetSales();

		});

	}

	/**
	 * GAEC sous dispense, deux associés, 600,00 et 400,00, 10,01 à rendre : 10,01 × 600 / 1 000 = 6,006 → 6,01 et
	 * 10,01 × 400 / 1 000 = 4,004 → 4,00 (CL-60). Non assujetti, rien n'est à rendre.
	 */
	public function testGaecReversal(): void {

		$this->openAssociateAccount('45511');
		$this->openAssociateAccount('45512');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::label($accountingMode, $hasVat);
			$vatRate = $hasVat ? 5.5 : 0.0;
			$isAccounting = ($accountingMode === FinancialYear::ACCOUNTING);

			$this->setRegime($accountingMode, $hasVat, \structure\StructureSetting::CATEGORIE_GAEC, FinancialYear::EXEMPTION);

			$eCustomerFirst = $this->createCustomer('Premier', '45511');
			$eCustomerSecond = $this->createCustomer('Second', '45512');
			$this->createSale($eCustomerFirst, 600.0, $vatRate, '2026-05-02');
			$this->createSale($eCustomerSecond, 400.0, $vatRate, '2026-05-03');

			$this->save($this->getData(), ['value' => [
				ClosingSelfConsumptionLib::getIndex($eCustomerFirst, $vatRate, '2026-12-31') => '600',
				ClosingSelfConsumptionLib::getIndex($eCustomerSecond, $vatRate, '2026-12-31') => '400',
			]]);

			$data = $this->getData();

			$this->assertEquals($hasVat, $data['reversal']['isShown'], $label.', la TVA à rendre se montre une fois la valeur dite');
			$this->assertEquals(1000.0, $data['consumed'], $label.', la valeur consommée');

			$fw = new \FailWatch();
			$this->saveReversal($data, ['amount' => '10.01']);

			if($hasVat === FALSE) {

				$this->assertTrue($fw->has('SelfConsumptionReversal::notDue'), $label.', refusé sans assujettissement');

			} else {

				$this->assertTrue($fw->ok(), $label.', aucun refus, lu : '.json_encode($fw->get()));

				$data = $this->getData();
				$eSelfConsumptionReversal = $data['reversal']['eSelfConsumptionReversal'];

				$this->assertEquals(10.01, $eSelfConsumptionReversal['amount'], $label.', le montant');
				$this->assertEquals('2026-12-31', $eSelfConsumptionReversal['date'], $label.', daté du 31/12 que l\'exercice contient');
				$this->assertEquals($isAccounting ? [
					['45511', \journal\Operation::DEBIT, 6.01],
					['45512', \journal\Operation::DEBIT, 4.0],
					['44552', \journal\Operation::CREDIT, 10.01],
				] : [], $this->readGroup($eSelfConsumptionReversal['hash']), $label.', les parts au prorata');
				$this->assertTrue($data['isComplete'], $label.', le point est complet');

				SelfConsumptionReversalLib::delete($eSelfConsumptionReversal);

			}

			$this->save($this->getData(), ['value' => []]);

			$this->forgetSales();

		});

	}

	/**
	 * Le compte qui remplace le 108 (R20) : 6352 reçoit 37,50, un compte vide ou un compte de TVA est refusé, et
	 * sans 108 actif ni remplacement l'écriture est refusée. Seul l'exploitant individuel au réel assujetti
	 * écrit ce groupe.
	 */
	public function testIndividualReversalAccount(): void {

		$this->setRegime(FinancialYear::ACCOUNTING, TRUE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		$eCustomer = $this->createCustomer('Exploitant', NULL);
		$this->createSale($eCustomer, 1000.0, 5.5, '2026-06-15');

		$this->save($this->getData(), ['value' => [ClosingSelfConsumptionLib::getIndex($eCustomer, 5.5, '2026-12-31') => '1000']]);

		foreach(['' => 'vide', '44552' => 'de TVA'] as $account => $description) {

			$fw = new \FailWatch();
			$this->saveReversal($this->getData(), ['amount' => '37.50', 'account' => $account]);

			$this->assertTrue($fw->has('SelfConsumptionReversal::account.check'), 'un compte '.$description.' est refusé');
			$this->assertTrue($this->getData()['reversal']['eSelfConsumptionReversal']->empty(), 'rien n\'est enregistré avec un compte '.$description);

		}

		$fw = new \FailWatch();
		$this->saveReversal($this->getData(), ['amount' => '37.50', 'account' => '6352']);
		$this->assertTrue($fw->ok(), '6352 est admis, lu : '.json_encode($fw->get()));

		$eSelfConsumptionReversal = $this->getData()['reversal']['eSelfConsumptionReversal'];

		$this->assertEquals([
			['6352', \journal\Operation::DEBIT, 37.5],
			['44552', \journal\Operation::CREDIT, 37.5],
		], $this->readGroup($eSelfConsumptionReversal['hash']), '6352 au débit à la place du 108');

		SelfConsumptionReversalLib::delete($eSelfConsumptionReversal);

		// Sans le Lib : désactiver un compte par l'écran demande qu'aucune écriture ne le porte, ce que le décor ne garantit pas
		\account\Account::model()
			->whereFinancialYear($this->eFinancialYear)
			->whereClass(\account\AccountSetting::OWNER_S_ACCOUNT_CLASS)
			->update(['status' => \account\Account::INACTIVE]);

		\account\AccountLib::emptyCache($this->eStructure, $this->eFinancialYear);

		$data = $this->getData();

		$this->assertTrue($data['reversal']['eAccountOwner']->empty(), 'le 108 inactif n\'est pas proposé');

		$fw = new \FailWatch();
		$this->saveReversal($data, ['amount' => '37.50']);

		$this->assertTrue($fw->has('SelfConsumptionReversal::ownerAccount'), 'sans 108 actif ni remplacement, l\'écriture est refusée');
		$this->assertEquals(NULL, $this->getData()['reversal']['eSelfConsumptionReversal']['hash'], 'aucun groupe');

	}

	/**
	 * Un groupe numéroté tient sa place au FEC : la valeur ne change plus et ne s'efface plus. Un exercice clos
	 * ne se modifie plus du tout.
	 */
	public function testValidatedAndClosed(): void {

		$this->setRegime(FinancialYear::ACCOUNTING, TRUE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		$eCustomer = $this->createCustomer('Exploitant', NULL);
		$this->createSale($eCustomer, 1000.0, 5.5, '2026-06-15');

		$index = ClosingSelfConsumptionLib::getIndex($eCustomer, 5.5, '2026-12-31');

		$this->save($this->getData(), ['value' => [$index => '1000']]);

		$eSelfConsumption = $this->getData()['rows'][$index]['eSelfConsumption'];

		// Sans le Lib : la numérotation passe par la validation de l'exercice, le cas n'éprouve que le groupe numéroté
		\journal\Operation::model()
			->whereHash($eSelfConsumption['hash'])
			->update(['number' => 990001]);

		$fw = new \FailWatch();
		$this->save($this->getData(), ['value' => [$index => '1200']]);

		$this->assertTrue($fw->has('SelfConsumption::validated'), 'une valeur numérotée ne change plus');
		$this->assertEquals(1000.0, $this->getData()['rows'][$index]['eSelfConsumption']['value'], 'la valeur reste');

		$fw = new \FailWatch();
		$this->save($this->getData(), ['value' => [$index => '1000']]);

		$this->assertTrue($fw->ok(), 'la même valeur passe, lu : '.json_encode($fw->get()));
		$this->assertEquals($eSelfConsumption['hash'], $this->getData()['rows'][$index]['eSelfConsumption']['hash'], 'et son groupe ne bouge pas');

		$this->closeFinancialYear();
		$this->eFinancialYear = FinancialYearLib::getById($this->eFinancialYear['id']);

		$data = $this->getData();

		$this->assertFalse($data['isEditable'], 'un exercice clos ne se modifie plus');

		// L'écran part des valeurs enregistrées, jamais de valeurs saisies : il relit ce qui est passé, sans geste
		$html = new ClosingSelfConsumptionUi()->closeCheckDetail($this->eStructure, $this->eFinancialYear, $data);
		$this->assertEquals([TRUE, FALSE], [str_contains($html, s("Écritures passées")), str_contains($html, s("Reprenez les écritures"))], 'exercice clos : les écritures passées, aucune demande de les reprendre');

		$fw = new \FailWatch();
		$this->save($data, ['value' => [$index => '900']]);

		$this->assertTrue($fw->ko(), 'aucune valeur ne s\'y change');
		$this->assertEquals(1000.0, (float)$this->getData()['rows'][$index]['eSelfConsumption']['value'], 'la valeur enregistrée reste');

	}

	/**
	 * Clos entre la lecture de la page et le geste : la reconnaissance, comme son retrait, se juge sous le verrou et ne
	 * change rien au point de l'exercice clos.
	 */
	public function testRecognitionOnAStaleYearIsRefused(): void {

		foreach([TRUE, FALSE] as $isRecognized) {

			$label = $isRecognized ? 'reconnaître' : 'ne plus reconnaître';

			// Un exercice terminé : le point d'un exercice en cours ne se coche pas
			$this->setClock('2027-02-01 10:00:00');

			$this->setRegime(FinancialYear::ACCOUNTING, TRUE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$eFinancialYearStale = FinancialYearLib::getById($this->eFinancialYear['id']);

			if($isRecognized === FALSE) {
				CheckLib::verify($this->eFinancialYear, ClosingSelfConsumptionLib::CHECK_MANUAL, ['amount' => 500.0]);
			}

			$before = CheckLib::getByFinancialYear($this->eFinancialYear)->getColumn('checkKey');

			$this->assertTrue($eFinancialYearStale->acceptCheck(), $label.' : contrôle du décor, l\'exercice lu accepte le geste');

			// Le texte du refus lit la tenue de l'exercice que la page a chargé
			\structure\Structure::getConnected()['eFinancialYear'] = $eFinancialYearStale;

			// La clôture concurrente, sans le Lib : seul compte ici le statut qu'elle écrit
			FinancialYear::model()->update($this->eFinancialYear, ['status' => FinancialYear::CLOSE, 'closeDate' => '2027-02-01 09:59:00']);

			$fail = NULL;

			try {
				ClosingSelfConsumptionLib::recognizeManual($eFinancialYearStale, ['signature' => ['amount' => 500.0]], $isRecognized);
			} catch(\FailAction $e) {
				$fail = $e->getFailWatch()->format()[0][1] ?? NULL;
			}

			$this->assertTrue(str_starts_with((string)$fail, 'Quelqu\'un vient de clôturer cet exercice'), $label.' : refusé par un message, lu '.$fail);
			$this->assertEquals($before, CheckLib::getByFinancialYear($this->eFinancialYear)->getColumn('checkKey'), $label.' : le point ne bouge pas');

			$this->tearDown();
			$this->setUp();

		}

	}

	/**
	 * Quelqu'un clôture pendant que la page reste ouverte : chacun de ses gestes reçoit un message, et rien n'est
	 * écrit. Sur le même exercice encore ouvert, l'enregistrement passe : le refus vient bien de la clôture.
	 */
	public function testGesturesOfClosedFinancialYear(): void {

		$eUser = \user\ConnectionLib::getOnline();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eUser) {

			$label = self::label($accountingMode, $hasVat);
			$vatRate = $hasVat ? 5.5 : 0.0;

			$this->setRegime($accountingMode, $hasVat, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$eCustomer = $this->createCustomer('Exploitant', NULL);
			$this->createSale($eCustomer, 1000.0, $vatRate, '2026-06-15');

			$index = ClosingSelfConsumptionLib::getIndex($eCustomer, $vatRate, '2026-12-31');
			$input = ['id' => (string)$this->eFinancialYear['id']];

			$thrown = $this->replayPage('financialYear/selfConsumption', 'doSave', 'POST', $eUser, $input + ['value' => [$index => '1000']], ['structure' => (string)self::STRUCTURE]);
			$this->assertEquals(\ReloadAction::class, $thrown::class, $label.', exercice ouvert : la valeur est enregistrée, lu : '.$this->describeThrown($thrown));

			$this->closeFinancialYear();

			$before = $this->readWritten();

			foreach([
				'doSave' => ['value' => [$index => '900']],
				'doReversal' => ['amount' => '10'],
				'doDeleteReversal' => [],
				'doRecognizeManual' => [],
				'doUnrecognizeManual' => [],
			] as $action => $posted) {

				$thrown = $this->replayPage('financialYear/selfConsumption', $action, 'POST', $eUser, $input + $posted, ['structure' => (string)self::STRUCTURE]);

				$this->assertEquals(
					'financialYear\\FinancialYear::checkClosed',
					($thrown instanceof \FailAction) ? new \ReflectionProperty(\FailAction::class, 'fail')->getValue($thrown) : NULL,
					$label.', '.$action.' : le message de la clôture, lu : '.$this->describeThrown($thrown)
				);
				$this->assertEquals($before, $this->readWritten(), $label.', '.$action.' : rien n\'est écrit');

			}

			$this->forgetSales();

		});

	}

	/** Les valeurs et les montants enregistrés, et le nombre d'écritures de l'exercice. */
	private function readWritten(): array {

		return [
			SelfConsumption::model()->select(['id', 'value'])->whereFinancialYear($this->eFinancialYear)->sort(['id' => SORT_ASC])->getCollection()->getColumn('value'),
			SelfConsumptionReversal::model()->whereFinancialYear($this->eFinancialYear)->count(),
			\journal\Operation::model()->whereFinancialYear($this->eFinancialYear)->count(),
		];

	}

	/**
	 * Assujettie au 01/07 (CL-17) : deux périodes, une valeur par période. La société collecte la TVA sur la
	 * seconde seulement : 300,00 au 30/06 sans 44571, 500,00 × 20 % = 100,00 au 31/12.
	 */
	public function testVatFromJuly(): void {

		$this->openAssociateAccount('45511');

		$this->setRegime(FinancialYear::ACCOUNTING, FALSE, self::LEGAL_CATEGORY_COMPANY);

		// Sans build() : il vérifierait la date d'effet contre le jour, et le cas a besoin d'une date fixée
		$eConfigurationHistory = new \structure\ConfigurationHistory([
			'structure' => $this->eStructure,
			'field' => 'hasVat',
			'value' => ['hasVat' => TRUE],
			'effectiveAt' => '2026-07-01',
		]);

		\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

		\structure\ConfigurationLib::forget($this->eStructure);

		$eCustomer = $this->createCustomer('Associé', '45511');

		// Sans build() : les deux ventes se créent après le changement, sous le réglage que la tâche de la nuit aurait posé.
		// Celle de mars, saisie après coup, porte donc une TVA que sa période écarte
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => TRUE]);

		\structure\ConfigurationLib::forget($this->eStructure);

		$this->createSale($eCustomer, 300.0, 20.0, '2026-03-10');
		$this->createSale($eCustomer, 500.0, 20.0, '2026-09-10');

		$data = $this->getData();

		$this->assertEquals([
			['start' => '2026-01-01', 'end' => '2026-06-30', 'hasVat' => FALSE],
			['start' => '2026-07-01', 'end' => '2026-12-31', 'hasVat' => TRUE],
		], $data['periods'], 'deux périodes');

		$indexJune = ClosingSelfConsumptionLib::getIndex($eCustomer, 20.0, '2026-06-30');
		$indexDecember = ClosingSelfConsumptionLib::getIndex($eCustomer, 20.0, '2026-12-31');

		$this->assertEquals([$indexJune, $indexDecember], array_keys($data['rows']), 'une ligne par période');

		$this->save($data, ['value' => [$indexJune => '300', $indexDecember => '500']]);

		$data = $this->getData();

		$this->assertEquals([
			['45511', \journal\Operation::DEBIT, 300.0],
			['73', \journal\Operation::CREDIT, 300.0],
		], $this->readGroup($data['rows'][$indexJune]['eSelfConsumption']['hash']), 'au 30/06, aucun 44571');

		$this->assertEquals([
			['45511', \journal\Operation::DEBIT, 600.0],
			['73', \journal\Operation::CREDIT, 500.0],
			['44571', \journal\Operation::CREDIT, 100.0],
		], $this->readGroup($data['rows'][$indexDecember]['eSelfConsumption']['hash']), 'au 31/12, la TVA collectée');

	}

	/**
	 * Au livre des recettes (CL-64), un client sans valeur fait paraître l'avertissement, qui tombe une fois la
	 * valeur et la TVA à rendre enregistrées. La clôture n'est jamais refusée pour lui.
	 */
	public function testCashReceiptsCause(): void {

		$this->setRegime(FinancialYear::CASH_RECEIPTS, TRUE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		$eCustomer = $this->createCustomer('Exploitant', NULL);
		$this->createSale($eCustomer, 1000.0, 5.5, '2026-06-15');

		$this->assertTrue(in_array('notClosedSelfConsumption', $this->getCashReceiptsFailing()), 'l\'avertissement paraît');
		$this->assertFalse(in_array('notClosedSelfConsumption', ClosingLib::CLOSE_REFUSALS_CASH_RECEIPTS), 'il ne refuse pas la clôture');

		$this->save($this->getData(), ['value' => [ClosingSelfConsumptionLib::getIndex($eCustomer, 5.5, '2026-12-31') => '1000']]);

		$this->assertTrue(in_array('notClosedSelfConsumption', $this->getCashReceiptsFailing()), 'il reste tant que la TVA à rendre manque');

		$this->saveReversal($this->getData(), ['amount' => '37.50']);

		$this->assertFalse(in_array('notClosedSelfConsumption', $this->getCashReceiptsFailing()), 'il tombe une fois les deux enregistrés');

	}

	/**
	 * Au livre des recettes comme au réel (R17, R42), une valeur sans compte débité ouvert ne s'écrit pas et
	 * laisse le point à faire : une société dont la fiche ne porte pas de compte courant, puis un exploitant
	 * individuel dont le 108 est désactivé. Les deux sont non assujettis, pour que seule la valeur compte.
	 */
	public function testCashReceiptsWithoutCounterpart(): void {

		$this->setRegime(FinancialYear::CASH_RECEIPTS, FALSE, self::LEGAL_CATEGORY_COMPANY);

		$eCustomer = $this->createCustomer('Associé', NULL);
		$this->createSale($eCustomer, 500.0, 0.0, '2026-05-10');
		$index = ClosingSelfConsumptionLib::getIndex($eCustomer, 0.0, '2026-12-31');

		$this->save($this->getData(), ['value' => [$index => '500']]);

		$data = $this->getData();

		$this->assertEquals(500.0, $data['rows'][$index]['eSelfConsumption']['value'], 'société, la valeur est enregistrée');
		$this->assertFalse($data['rows'][$index]['isWritten'], 'société, rien ne s\'écrit sans compte courant');
		$this->assertFalse($data['isWritten'], 'société, aucune écriture passée à annoncer');
		$this->assertFalse($data['isValueComplete'], 'société, la valeur reste en attente');
		$this->assertTrue(in_array('notClosedSelfConsumption', $this->getCashReceiptsFailing()), 'société, l\'avertissement reste');

		$this->forgetSales();

		$this->setRegime(FinancialYear::CASH_RECEIPTS, FALSE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		// Sans le Lib : désactiver un compte par l'écran demande qu'aucune écriture ne le porte, ce que le décor ne garantit pas
		\account\Account::model()
			->whereFinancialYear($this->eFinancialYear)
			->whereClass(\account\AccountSetting::OWNER_S_ACCOUNT_CLASS)
			->update(['status' => \account\Account::INACTIVE]);

		\account\AccountLib::emptyCache($this->eStructure, $this->eFinancialYear);

		$eCustomer = $this->createCustomer('Exploitant', NULL);
		$this->createSale($eCustomer, 300.0, 0.0, '2026-06-15');
		$index = ClosingSelfConsumptionLib::getIndex($eCustomer, 0.0, '2026-12-31');

		$this->save($this->getData(), ['value' => [$index => '300']]);

		$data = $this->getData();

		$this->assertTrue($data['rows'][$index]['eAccountCounterpart']->empty(), 'exploitant, le 108 désactivé n\'est pas retenu');
		$this->assertFalse($data['rows'][$index]['isWritten'], 'exploitant, rien ne s\'écrit');
		$this->assertFalse($data['isValueComplete'], 'exploitant, la valeur reste en attente');
		$this->assertTrue(in_array('notClosedSelfConsumption', $this->getCashReceiptsFailing()), 'exploitant, l\'avertissement reste');

	}

	/**
	 * Une vente de 100,00 HT à 20 %, importée pour 120,00 TTC par l'ancienne source des ventes, sort du relevé, qui
	 * ne montre que la vente non importée, et le point en donne le nombre et le total (R31). Son groupe supprimé au
	 * journal, elle quitte ce signal et revient au relevé.
	 */
	public function testImportedSalesAreSignaled(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::label($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$eCustomer = $this->createCustomer('Exploitant', NULL);
			$eSaleImported = $this->createSale($eCustomer, 100.0, $hasVat ? 20.0 : 0.0, '2026-02-10');
			$this->createSale($eCustomer, 250.0, $hasVat ? 5.5 : 0.0, '2026-02-11');

			$amountImported = $hasVat ? 120.0 : 100.0;
			$indexImported = ClosingSelfConsumptionLib::getIndex($eCustomer, $hasVat ? 20.0 : 0.0, '2026-12-31');
			$index = ClosingSelfConsumptionLib::getIndex($eCustomer, $hasVat ? 5.5 : 0.0, '2026-12-31');

			// Le groupe que l'ancien import écrivait pour une vente : 108 D / 73 C sous la lettre de l'autoconsommation
			$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_SELF_CONSUMPTION);
			$this->writeLine('2026-02-10', $hash, '108', \journal\Operation::DEBIT, $amountImported);
			$this->writeLine('2026-02-10', $hash, '73', \journal\Operation::CREDIT, $amountImported);

			// Sans le Lib : l'import qui marquait la vente n'existe plus, le cas pose la trace qu'il a laissée
			\selling\Sale::model()
				->whereId($eSaleImported)
				->update(['accountingHash' => $hash]);

			$data = $this->getData();

			$this->assertEquals([$index], array_keys($data['rows']), $label.', le relevé ne montre que la vente non importée');
			$this->assertEquals(250.0, $data['rows'][$index]['amountExcludingVat'], $label.', son total hors taxe');
			$this->assertEquals(['count' => 1, 'amount' => $amountImported], $data['importedSales'], $label.', 1 vente importée, à son prix TTC');
			$this->assertEquals(0.0, $data['manual']['amount'], $label.', son 73 n\'est pas compté comme une écriture à la main');

			\journal\OperationLib::deleteByHash($hash);

			$data = $this->getData();

			$this->assertEquals(NULL, \selling\SaleLib::getById($eSaleImported['id'])['accountingHash'], $label.', le groupe supprimé, la vente n\'est plus marquée');
			$this->assertEquals(['count' => 0, 'amount' => 0.0], $data['importedSales'], $label.', elle quitte le signal');
			$this->assertEquals($hasVat ? 100.0 : 350.0, $data['rows'][$indexImported]['amountExcludingVat'], $label.', et revient au relevé, sans TVA sur la même ligne que l\'autre');

			$this->forgetSales();

		});

	}

	/**
	 * Une vente de 200,00 HT à l'exploitant déclaré, réglée par un virement rapproché, de 211,00 à 5,5 % ou de 200,00
	 * sans TVA : l'import du règlement crédite le 108, contre la banque au réel, le mouvement rapproché en tenant lieu au
	 * livre des recettes, et aucun produit. La vente reste au relevé pour 200,00, et sa valeur saisie donne 108 D / 73 C :
	 * elle n'est comptée qu'une fois, au 73. Les deux lignes du 108 ont le tiers du client. Assujettie, le 108 garde au
	 * crédit les 11,00 de TVA que la vente facture, la valeur prélevée par un exploitant individuel n'étant pas taxée à
	 * la clôture (`SelfConsumptionLib::isTaxed()`).
	 */
	public function testPaidSaleIsCountedOnce(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::label($accountingMode, $hasVat);
			$vatRate = $hasVat ? 5.5 : 0.0;

			$this->setRegime($accountingMode, $hasVat, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$eCustomer = $this->createCustomer('Exploitant', NULL);
			$eSale = $this->createSale($eCustomer, 200.0, $vatRate, '2026-04-10');
			$amount = $eSale['priceIncludingVat'];
			$this->assertEquals($hasVat ? 211.0 : 200.0, $amount, $label.', le prix de la vente');

			$eCashflow = $this->createSaleReconciled($eSale, '2026-04-12', $amount);

			$this->importMonth('sale', '2026-04-01', new \cash\Register());

			$ePayment = \payment\Payment::model()
				->select(['accountingHash'])
				->whereSale($eSale)
				->get();

			$expected = [['108', \journal\Operation::CREDIT, $amount]];

			if($accountingMode === FinancialYear::ACCOUNTING) {
				array_unshift($expected, [\account\AccountSetting::BANK_ACCOUNT_CLASS, \journal\Operation::DEBIT, $amount]);
			}

			$this->assertEquals($expected, $this->readGroupSorted($ePayment['accountingHash']), $label.', le règlement crédite le 108, aucun produit');
			$this->assertTrue(\journal\OperationCashflow::model()->whereCashflow($eCashflow)->whereHash($ePayment['accountingHash'])->exists(), $label.', ses écritures tiennent au mouvement rapproché');

			$data = $this->getData();
			$index = ClosingSelfConsumptionLib::getIndex($eCustomer, $vatRate, '2026-12-31');

			$this->assertEquals(1, $data['rows'][$index]['sales'], $label.', la vente reste au relevé');
			$this->assertEquals(200.0, $data['rows'][$index]['amountExcludingVat'], $label.', pour son total hors taxe');
			$this->assertEquals(['count' => 0, 'amount' => 0.0], $data['importedSales'], $label.', elle n\'est pas signalée comme importée');

			$this->save($data, ['value' => [$index => '200']]);

			$eSelfConsumption = $this->getData()['rows'][$index]['eSelfConsumption'];

			$this->assertEquals([
				['108', \journal\Operation::DEBIT, 200.0],
				['73', \journal\Operation::CREDIT, 200.0],
			], $this->readGroup($eSelfConsumption['hash']), $label.', la clôture débite le 108 et crédite le 73');
			$this->assertEquals(0, $this->countProductLines([$ePayment['accountingHash'], $eSelfConsumption['hash']]), $label.', rien au 70');

			$eThirdParty = $this->getThirdPartyOwner($ePayment['accountingHash']);

			$this->assertTrue($eThirdParty->notEmpty(), $label.', le règlement pose le tiers du client sur le 108');
			$this->assertTrue($this->getThirdPartyOwner($eSelfConsumption['hash'])->is($eThirdParty), $label.', la clôture pose le même tiers sur le 108, pour le lettrage');

			$this->forgetSales();

		});

	}

	/**
	 * Le même cas encaissé au cahier de caisse : l'encaissement de 211,00, ou de 200,00 sans TVA, crédite le 108
	 * contre la caisse, et la vente reste au relevé.
	 */
	public function testRegisterSaleIsCountedOnce(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::label($accountingMode, $hasVat);
			$vatRate = $hasVat ? 5.5 : 0.0;

			$this->setRegime($accountingMode, $hasVat, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$eCustomer = $this->createCustomer('Exploitant', NULL);
			$eSale = $this->createSale($eCustomer, 200.0, $vatRate, '2026-04-10');
			$amount = $eSale['priceIncludingVat'];
			$this->assertEquals($hasVat ? 211.0 : 200.0, $amount, $label.', le prix de la vente');

			[$eRegister, $eCash] = $this->createSaleInRegister($eSale, '2026-04-12');

			$this->importMonth('cash', '2026-04-01', $eRegister);

			$hash = \cash\Cash::model()
				->select(['accountingHash'])
				->whereId($eCash)
				->get()['accountingHash'];

			$this->assertEquals([
				[\cash\RegisterFixtureTest::ACCOUNT_REGISTER, \journal\Operation::DEBIT, $amount],
				['108', \journal\Operation::CREDIT, $amount],
			], $this->readGroupSorted($hash), $label.', l\'encaissement crédite le 108 contre la caisse');

			$data = $this->getData();
			$index = ClosingSelfConsumptionLib::getIndex($eCustomer, $vatRate, '2026-12-31');

			$this->assertEquals(200.0, $data['rows'][$index]['amountExcludingVat'], $label.', la vente reste au relevé');
			$this->assertEquals(['count' => 0, 'amount' => 0.0], $data['importedSales'], $label.', sans être signalée');
			$this->assertEquals(0, $this->countProductLines([$hash]), $label.', rien au 70');

			$this->forgetSales();

		});

	}

	/**
	 * Une vente et un retour de 50,00 TTC, au compte de l'exploitant individuel et au compte courant d'un associé, réglés
	 * par un virement rapproché : 47,39 HT à 5,5 %, soit 2,61 de TVA, ou 50,00 sans TVA. Le règlement débite le 512 au
	 * libellé du virement et crédite la contrepartie, le remboursement fait l'inverse, à l'export comme à l'import. Au
	 * livre des recettes, la contrepartie est seule. Les lignes sont comparées en entier : ni 70 ni 4457.
	 */
	public function testPaymentAndRefundByBankOperation(): void {

		$this->openAssociateAccount('45511');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			foreach(self::COUNTERPARTS as $counterpart => [$legalCategory, $accountNumber]) {

				$this->setRegime($accountingMode, $hasVat, $legalCategory);

				foreach([50.0, -50.0] as $amount) {

					$label = self::label($accountingMode, $hasVat).', '.$counterpart.', '.$amount;

					$eSale = $this->createSaleFifty($this->createCustomer('Réglé en banque', $accountNumber), $amount, $hasVat);

					$this->assertEquals($amount, $eSale['priceIncludingVat'], $label.', le prix de la vente');

					$this->createSaleReconciled($eSale, '2026-04-12', $amount);

					$this->assertEquals(
						$this->getSettlementLines($accountingMode, $amount, (string)$counterpart, \account\AccountSetting::BANK_ACCOUNT_CLASS, 'Virement du décor', (string)$eSale['document']),
						$this->exportSale($eSale),
						$label.', à l\'export'
					);

					$this->importMonth('sale', '2026-04-01', new \cash\Register());

					$this->assertEquals(
						$this->getSettlementLines($accountingMode, $amount, (string)$counterpart, \account\AccountSetting::BANK_ACCOUNT_CLASS, 'Virement du décor', \selling\SaleUi::getName($eSale)),
						$this->readPaymentLines($eSale),
						$label.', à l\'import'
					);

				}

			}

			$this->forgetSales();

		});

	}

	/**
	 * Les mêmes montants sans opération bancaire. L'import ne prend un tel règlement que par la cagnotte, au compte des
	 * cagnottes de la structure. L'export prend les deux : la cagnotte à ce même compte, un autre mode au compte d'attente.
	 */
	public function testPaymentAndRefundWithoutBankOperation(): void {

		$this->openAssociateAccount('45511');

		\selling\ConfigurationLib::updateProperty($this->eStructure, 'walletCustomerAccountNumber', '4191');

		$eMethodWallet = \bank\BankFixtureTest::createMethodByFqn($this->eStructure, \payment\MethodLib::WALLET, 'Cagnotte');
		$eMethodTransfer = \bank\BankFixtureTest::createTransferMethod($this->eStructure);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use ($eMethodWallet, $eMethodTransfer) {

			foreach(self::COUNTERPARTS as $counterpart => [$legalCategory, $accountNumber]) {

				$this->setRegime($accountingMode, $hasVat, $legalCategory);

				foreach([50.0, -50.0] as $amount) {

					$label = self::label($accountingMode, $hasVat).', '.$counterpart.', '.$amount;

					$eSaleTransfer = $this->createSalePaid($this->createCustomer('Réglé sans banque', $accountNumber), $amount, $hasVat, $eMethodTransfer);

					$this->assertEquals(
						$this->getSettlementLines($accountingMode, $amount, (string)$counterpart, (string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS, (string)$eSaleTransfer['document'], (string)$eSaleTransfer['document']),
						$this->exportSale($eSaleTransfer),
						$label.', virement sans opération, à l\'export'
					);

					$eCustomerWallet = $this->createCustomer('Réglé par cagnotte', $accountNumber);
					\payment\WalletLib::enable($eCustomerWallet, 200.0);

					$eSaleWallet = $this->createSalePaid(\selling\CustomerLib::getById($eCustomerWallet['id']), $amount, $hasVat, $eMethodWallet);

					$this->assertEquals(
						$this->getSettlementLines($accountingMode, $amount, (string)$counterpart, '4191', (string)$eSaleWallet['document'], (string)$eSaleWallet['document']),
						$this->exportSale($eSaleWallet),
						$label.', cagnotte, à l\'export'
					);

					$this->importMonth('wallet', '2026-04-01', new \cash\Register());

					$this->assertEquals(
						$this->getSettlementLines($accountingMode, $amount, (string)$counterpart, '4191', \selling\SaleUi::getName($eSaleWallet), \selling\SaleUi::getName($eSaleWallet)),
						$this->readPaymentLines($eSaleWallet),
						$label.', cagnotte, à l\'import'
					);

				}

			}

			$this->forgetSales();

		});

	}

	/**
	 * Le règlement d'une vente de 100,00 HT à 20 % importé au produit quand le client était ordinaire : déclaré
	 * ensuite, la vente sort du relevé et le point la signale pour son prix de 120,00 TTC, comme une vente importée,
	 * tandis qu'une vente de 50,00 HT livrée en juin y reste. Au livre des recettes, le règlement écrit le produit sans attendre la pièce de la vente.
	 */
	public function testPaymentImportedBeforeDeclarationIsSignaled(): void {

		$this->setRegime(FinancialYear::CASH_RECEIPTS, TRUE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		$eCustomer = $this->createCustomer('Exploitant', NULL);

		// Sans le Lib : la fiche passe par l'écran comptable du client, que le cas n'a pas à traverser
		\selling\Customer::model()->update($eCustomer, ['accountingNature' => NULL]);

		$eSale = $this->createSale($eCustomer, 100.0, 20.0, '2026-05-10');
		$this->createSaleReconciled($eSale, '2026-05-12', $eSale['priceIncludingVat']);

		$this->importMonth('sale', '2026-05-01', new \cash\Register());

		$hash = \payment\Payment::model()
			->select(['accountingHash'])
			->whereSale($eSale)
			->get()['accountingHash'];

		$this->assertEquals(1, $this->countProductLines([$hash]), 'client ordinaire, le règlement est importé au produit');

		\selling\Customer::model()->update($eCustomer, ['accountingNature' => \selling\Customer::SELF_CONSUMPTION]);

		$this->createSale($eCustomer, 50.0, 20.0, '2026-06-10');

		$data = $this->getData();
		$index = ClosingSelfConsumptionLib::getIndex($eCustomer, 20.0, '2026-12-31');

		$this->assertEquals([1, 50.0], [$data['rows'][$index]['sales'], $data['rows'][$index]['amountExcludingVat']], 'déclaré ensuite, la vente importée sort du relevé, la vente de juin y reste');
		$this->assertEquals(['count' => 1, 'amount' => 120.0], $data['importedSales'], '1 vente importée, 120,00 TTC');

	}

	/**
	 * Une vente de 120,00 TTC réglée par deux virements de 60,00, le premier importé quand le client était
	 * ordinaire : à l'engagement la pièce de la vente entre avec lui, au livre des recettes il écrit le produit.
	 * Déclaré ensuite, le client n'y change rien, la vente étant déjà au journal au prix de vente : le second
	 * règlement solde le 411 à l'engagement et écrit le produit au livre des recettes, rien au 108, et l'export
	 * de la vente écrit les mêmes comptes que le journal.
	 */
	public function testSaleImportedBeforeDeclarationKeepsItsPayments(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::label($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$eCustomer = $this->createCustomer('Exploitant', NULL);

			// Sans le Lib : la fiche passe par l'écran comptable du client, que le cas n'a pas à traverser
			\selling\Customer::model()->update($eCustomer, ['accountingNature' => NULL]);

			$eSale = $this->createSale($eCustomer, $hasVat ? 100.0 : 120.0, $hasVat ? 20.0 : 0.0, '2026-05-10');

			// À l'engagement, une pièce dont un article n'a pas de compte attend, et ses règlements avec elle
			$this->setItemsAccount($eSale);

			$this->createSaleReconciled($eSale, '2026-05-12', 60.0);
			$this->importMonth('sale', '2026-05-01', new \cash\Register());

			\selling\Customer::model()->update($eCustomer, ['accountingNature' => \selling\Customer::SELF_CONSUMPTION]);

			$this->createSaleReconciled($eSale, '2026-05-20', 60.0);
			$this->importMonth('sale', '2026-05-01', new \cash\Register());

			$hashes = \payment\Payment::model()
				->whereSale($eSale)
				->sort(['id' => SORT_ASC])
				->getColumn('accountingHash');

			$this->assertEquals(2, count(array_filter($hashes)), $label.', les deux règlements sont importés');

			$linesSecond = $this->readGroup($hashes[1]);
			$accountsSecond = array_column($linesSecond, 0);

			$this->assertFalse(in_array((string)\account\AccountSetting::OWNER_S_ACCOUNT_CLASS, $accountsSecond, TRUE), $label.', le second règlement ne crédite pas le 108, lu : '.json_encode($linesSecond));

			if($accountingMode === FinancialYear::ACCOUNTING) {
				$this->assertTrue(in_array([\account\AccountSetting::THIRD_ACCOUNT_RECEIVABLE_DEBT_CLASS, \journal\Operation::CREDIT, 60.0], $linesSecond, TRUE), $label.', il solde le 411 de la pièce, lu : '.json_encode($linesSecond));
			} else {
				$this->assertEquals(1, $this->countProductLines([$hashes[1]]), $label.', il écrit le produit, lu : '.json_encode($linesSecond));
			}

			$labelsExported = $this->exportSaleLabels($eSale);

			$this->assertFalse($this->hasClass($labelsExported, \account\AccountSetting::OWNER_S_ACCOUNT_CLASS), $label.', l\'export ne crédite pas le 108 non plus, lu : '.json_encode($labelsExported));
			$this->assertTrue($this->hasClass($labelsExported, \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS), $label.', il écrit le produit comme le journal, lu : '.json_encode($labelsExported));

			$this->forgetSales();

		});

	}

	/**
	 * Une vente de 100,00 HT livrée et réglée en 2026 au client déclaré, l'exercice 2026 clos ensuite. Sans
	 * valeur au relevé de 2026, que personne ne peut plus écrire, la vente n'est comptée nulle part si son règlement crédite
	 * le 108 : l'export l'écrit au produit, comme une vente ordinaire. Avec une valeur enregistrée avant la
	 * clôture pour ce client, le règlement crédite le 108.
	 */
	public function testSaleOfClosedFinancialYear(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = self::label($accountingMode, $hasVat);
			$vatRate = $hasVat ? 5.5 : 0.0;

			$this->setRegime($accountingMode, $hasVat, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$eCustomerAbsent = $this->createCustomer('Absent du relevé', NULL);
			$eCustomerWritten = $this->createCustomer('Au relevé', NULL);

			$eSaleAbsent = $this->createSale($eCustomerAbsent, 100.0, $vatRate, '2026-12-10');
			$eSaleWritten = $this->createSale($eCustomerWritten, 100.0, $vatRate, '2026-12-10');

			foreach([$eSaleAbsent, $eSaleWritten] as $eSale) {
				$this->setItemsAccount($eSale);
				$this->createSaleReconciled($eSale, '2026-12-20', $eSale['priceIncludingVat']);
			}

			$this->createSelfConsumption($eCustomerWritten, 100.0, $vatRate);

			$this->closeFinancialYear();

			$labelsAbsent = $this->exportSaleLabels($eSaleAbsent);

			$this->assertFalse($this->hasClass($labelsAbsent, \account\AccountSetting::OWNER_S_ACCOUNT_CLASS), $label.', sans valeur au relevé clos, rien au 108, lu : '.json_encode($labelsAbsent));
			$this->assertTrue($this->hasClass($labelsAbsent, \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS), $label.', la vente va au produit');

			$labelsWritten = $this->exportSaleLabels($eSaleWritten);

			$this->assertTrue($this->hasClass($labelsWritten, \account\AccountSetting::OWNER_S_ACCOUNT_CLASS), $label.', avec une valeur au relevé clos, le règlement crédite le 108, lu : '.json_encode($labelsWritten));
			$this->assertFalse($this->hasClass($labelsWritten, \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS), $label.', rien au produit');

			$this->forgetSales();

		});

	}

	/**
	 * Le générateur prépare ses ventes en une fois : une vente réglée au client déclaré ou quatre, la
	 * préparation part avec le même nombre de requêtes, et aucune pour une vente ordinaire.
	 */
	public function testFillDeclaredDoesNotGrowWithSales(): void {

		$this->setRegime(FinancialYear::CASH_RECEIPTS, FALSE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		$eCustomer = $this->createCustomer('Exploitant', NULL);
		$cFinancialYear = FinancialYearLib::getAll();

		$sales = [];

		foreach(['2026-03-10', '2026-03-11', '2026-03-12', '2026-03-13'] as $date) {
			$eSale = $this->createSale($eCustomer, 100.0, 0.0, $date);
			$this->createSaleReconciled($eSale, $date, $eSale['priceIncludingVat']);
			$sales[] = $eSale['id'];
		}

		$cSale = \preaccounting\SaleLib::getForAccounting($this->eStructure, new \Search(['from' => '2026-03-01', 'to' => '2026-03-31']))
			->find(fn(\selling\Sale $eSale) => in_array($eSale['id'], $sales, TRUE));

		$this->assertEquals(4, $cSale->count(), 'les quatre ventes du décor sont à exporter');

		$cSaleOne = $cSale->find(fn(\selling\Sale $eSale) => $eSale['id'] === $sales[0]);

		$queriesOne = $this->countQueries(fn() => ClosingSelfConsumptionLib::fillDeclared($cSaleOne, $cFinancialYear));
		$queriesFour = $this->countQueries(fn() => ClosingSelfConsumptionLib::fillDeclared($cSale, $cFinancialYear));

		$this->assertTrue($queriesOne > 0, 'la préparation lit les règlements des ventes déclarées');
		$this->assertEquals($queriesOne, $queriesFour, 'autant de requêtes pour une vente que pour quatre');
		$this->assertEquals(4, $cSale->find(fn(\selling\Sale $eSale) => ClosingSelfConsumptionLib::isDeclared($eSale))->count(), 'les quatre sont déclarées');

		\selling\Customer::model()->update($eCustomer, ['accountingNature' => NULL]);
		$cSaleOrdinary = \preaccounting\SaleLib::getForAccounting($this->eStructure, new \Search(['from' => '2026-03-01', 'to' => '2026-03-31']));

		$this->assertEquals(0, $this->countQueries(fn() => ClosingSelfConsumptionLib::fillDeclared($cSaleOrdinary, $cFinancialYear)), 'aucune requête sans client déclaré');

	}

	/**
	 * Ce qu'une structure prend pour elle ne se paie pas : une vente marquée jamais payée entre au relevé,
	 * 80,00 + 45,50 = 125,50 hors taxe sur deux ventes.
	 */
	public function testNeverPaidSalesAreCounted(): void {

		$this->setRegime(FinancialYear::CASH_RECEIPTS, FALSE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		$eCustomer = $this->createCustomer('Exploitant', NULL);
		$eSaleNeverPaid = $this->createSale($eCustomer, 80.0, 0.0, '2026-03-04');
		$this->createSale($eCustomer, 45.5, 0.0, '2026-03-05');

		// Sans le Lib : le statut de paiement se pose par l'écran de la vente, que le cas n'a pas à traverser
		\selling\Sale::model()
			->whereId($eSaleNeverPaid)
			->update(['paymentStatus' => \selling\Sale::NEVER_PAID]);

		$row = $this->getData()['rows'][ClosingSelfConsumptionLib::getIndex($eCustomer, 0.0, '2026-12-31')];

		$this->assertEquals(2, $row['sales'], 'les deux ventes, la jamais payée comprise');
		$this->assertEquals(125.5, $row['amountExcludingVat'], '80,00 + 45,50');

	}

	/**
	 * Une écriture au 73 de 500,00 passée à la main (R32) : reconnue, elle tient lieu de valeur et compte dans la
	 * valeur consommée ; une fois son montant changé, la reconnaissance retombe.
	 */
	public function testManualEntryIsRecognized(): void {

		$this->setRegime(FinancialYear::ACCOUNTING, TRUE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		$eCustomer = $this->createCustomer('Exploitant', NULL);
		$this->createSale($eCustomer, 1000.0, 5.5, '2026-06-15');

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$this->writeLine('2026-12-31', $hash, '108', \journal\Operation::DEBIT, 500.0);
		$eOperation = $this->writeLine('2026-12-31', $hash, '73', \journal\Operation::CREDIT, 500.0);

		$data = $this->getData();

		$this->assertEquals(500.0, $data['manual']['amount'], 'l\'écriture à la main est relevée');
		$this->assertFalse($data['manual']['isRecognized'], 'sans être reconnue');
		$this->assertFalse($data['isValueComplete'], 'la valeur reste à dire');

		// Un exercice terminé : le point d'un exercice en cours ne se coche pas
		$this->setClock('2027-02-01 10:00:00');

		ClosingSelfConsumptionLib::recognizeManual($this->eFinancialYear, $data['manual'], TRUE);

		$data = $this->getData();

		$this->assertTrue($data['manual']['isRecognized'], 'reconnue');
		$this->assertTrue($data['isValueComplete'], 'elle tient lieu de valeur');
		$this->assertEquals(500.0, $data['consumed'], 'la valeur consommée');

		// Sans le Lib : le cas éprouve la signature des lignes reconnues, pas la saisie d'une écriture
		\journal\Operation::model()
			->whereId($eOperation)
			->update(['amount' => 450.0]);

		$this->assertFalse($this->getData()['manual']['isRecognized'], 'la ligne changée fait retomber la reconnaissance');

	}

	/**
	 * La déclaration de l'année déjà déposée quand la TVA à rendre reste à écrire (R40) : le point le sait, au
	 * réel comme au livre des recettes.
	 */
	public function testDeclarationAlreadyFiled(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			$label = self::label($accountingMode, $hasVat);

			$this->setRegime($accountingMode, $hasVat, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			$eCustomer = $this->createCustomer('Exploitant', NULL);
			$this->createSale($eCustomer, 1000.0, 5.5, '2026-06-15');

			$this->assertFalse($this->getData()['reversal']['isDeclared'], $label.', aucune déclaration déposée');

			$eDeclaration = new \vat\Declaration([
				'from' => '2026-01-01',
				'to' => '2026-12-31',
				'limit' => '2027-05-05',
				'status' => \vat\Declaration::DECLARED,
				'cerfa' => \vat\Declaration::CA12,
				'cerfaYear' => 2026,
				'financialYear' => $this->eFinancialYear,
				'data' => [],
			]);

			\vat\DeclarationLib::create($eDeclaration);

			$this->assertTrue($this->getData()['reversal']['isDeclared'], $label.', la déclaration de l\'année est déposée');

			\vat\Declaration::model()->delete($eDeclaration);

			$this->forgetSales();

		});

	}

	/**
	 * Le montant et son groupe sont enregistrés dans une seule transaction : le verrou pris sur l'exercice par le premier
	 * dure jusqu'au second. Le compte débité, consulté pendant l'écriture du groupe, relève les transactions ouvertes :
	 * celle du geste et celle de l'écriture, en plus de celle du test.
	 */
	public function testReversalIsSavedInOneTransaction(): void {

		$this->setRegime(FinancialYear::ACCOUNTING, TRUE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		$eCustomer = $this->createCustomer('Exploitant', NULL);
		$this->createSale($eCustomer, 1000.0, 5.5, '2026-06-15');
		$this->save($this->getData(), ['value' => [ClosingSelfConsumptionLib::getIndex($eCustomer, 5.5, '2026-12-31') => '1000']]);

		$data = $this->getData();

		$eSelfConsumptionReversal = ClosingSelfConsumptionLib::prepareReversal($this->eFinancialYear, $data, ['amount' => '37.50', 'account' => '6352']);

		$eAccountDebit = new class($eSelfConsumptionReversal['eAccountDebit']->getArrayCopy()) extends \account\Account {

			public static array $transactions = [];

			public function notEmpty(): bool {
				self::$transactions[] = array_sum(new \ReflectionProperty(\ModuleModel::class, 'dbTransactionStack')->getValue());
				return parent::notEmpty();
			}

		};

		$eSelfConsumptionReversal['eAccountDebit'] = $eAccountDebit;

		$before = array_sum(new \ReflectionProperty(\ModuleModel::class, 'dbTransactionStack')->getValue());

		$fw = new \FailWatch();
		ClosingSelfConsumptionLib::saveReversal($eSelfConsumptionReversal);

		$this->assertTrue($fw->ok(), 'le montant et son groupe sont enregistrés, lu : '.json_encode($fw->get()));
		$this->assertEquals([
			['6352', \journal\Operation::DEBIT, 37.5],
			['44552', \journal\Operation::CREDIT, 37.5],
		], $this->readGroup($eSelfConsumptionReversal['hash']), 'le groupe est passé');
		$this->assertEquals($before + 2, $eAccountDebit::$transactions[0] ?? NULL, 'le groupe est écrit dans la transaction du montant');

	}

	/** Comme la page : la préparation, puis l'écriture quand rien n'y a été refusé. */
	private function save(array $data, array $posted): void {

		$fw = new \FailWatch();

		$cSelfConsumption = ClosingSelfConsumptionLib::prepareSave($this->eFinancialYear, $data, $posted);

		if($fw->ok()) {
			ClosingSelfConsumptionLib::save($this->eFinancialYear, $data, $posted, $cSelfConsumption);
		}

	}

	private function saveReversal(array $data, array $posted): void {

		$fw = new \FailWatch();

		$eSelfConsumptionReversal = ClosingSelfConsumptionLib::prepareReversal($this->eFinancialYear, $data, $posted);

		if($fw->ok()) {
			ClosingSelfConsumptionLib::saveReversal($eSelfConsumptionReversal);
		}

	}

	private function getData(): ?array {

		return ClosingSelfConsumptionLib::getData($this->eStructure, $this->eFinancialYear);

	}

	private function getCashReceiptsFailing(): array {

		return ClosingLib::getCashReceiptsFailing(ClosingLib::getCashReceiptsChecks($this->eStructure, $this->eFinancialYear), ClosingLib::CLOSE_WARNINGS_CASH_RECEIPTS);

	}

	/**
	 * Une vente livrée et non réglée au client, d'un article au prix hors taxe donné : le relevé la lit tant
	 * qu'elle n'est pas importée.
	 */
	private function createSale(\selling\Customer $eCustomer, float $amountExcludingVat, float $vatRate, string $deliveredAt): \selling\Sale {

		$eSale = new \selling\Sale([
			'structure' => \structure\StructureLib::getById($this->eStructure['id']),
			'profile' => \selling\Sale::SALE,
			'customer' => $eCustomer,
			'type' => $eCustomer['type'],
			'taxes' => \selling\Sale::EXCLUDING,
			'vatApplication' => \selling\Sale::NORMAL,
			'preparationStatus' => \selling\Sale::DELIVERED,
			'deliveredAt' => $deliveredAt,
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
		]);

		\selling\SaleLib::fillVat($eSale);
		\selling\SaleLib::create($eSale);

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$input = [];

		foreach(['product' => '', 'nature' => \selling\Item::GOOD, 'organic' => \product\Product::NO, 'qualities' => [], 'name' => 'Légumes du décor', 'packaging' => '', 'locked' => \selling\Item::PRICE, 'unit' => '', 'unitPrice' => $amountExcludingVat, 'unitPriceDiscount' => '', 'number' => 1, 'price' => '', 'vatRate' => $vatRate] as $property => $value) {
			$input[$property][0] = $value;
		}

		$fw = new \FailWatch();
		$cItem = \selling\ItemLib::buildFromInput($eSale, $input, TRUE);
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('article du décor refusé : '.json_encode($fw->get())));

		\selling\ItemLib::createCollection($eSale, $cItem);

		return \selling\SaleLib::getById($eSale['id']);

	}

	/**
	 * Écarte du relevé les ventes du cas : le cas suivant de la boucle repart d'un exercice sans vente en
	 * autoconsommation. Les clients du cas gardent leurs valeurs, déjà retirées.
	 */
	private function forgetSales(): void {

		// Sans le Lib : écarter une vente de la comptabilité passe par l'écran des ventes, que le décor n'a pas à traverser
		\selling\Customer::model()
			->whereStructure($this->eStructure)
			->whereAccountingNature(\selling\Customer::SELF_CONSUMPTION)
			->update(['accountingIgnoredAt' => \Clock::datetime()]);

	}

	/** La structure telle que la page d'import la charge, avec ses exercices. */
	private function getStructureAccounting(): \structure\Structure {

		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);
		$eStructure['cFinancialYear'] = FinancialYearLib::getAll();
		$eStructure['eFinancialYear'] = $this->eFinancialYear;

		return $eStructure;

	}

	private function importMonth(string $type, string $from, \cash\Register $eRegister): void {

		$fw = new \FailWatch();

		\preaccounting\ImportLib::do($this->getStructureAccounting(), $type, $from, $eRegister, \invoicing\Invoicing::OUT);

		$this->assertTrue($fw->ok(), 'import du '.$from.' sans refus, lu : '.json_encode($fw->get()));

	}

	/**
	 * Un virement d'une part ou du tout de la vente sur un compte bancaire neuf, rapproché par le panneau : build() puis
	 * ReconciliationLib::create(), qui crée le règlement. Le modèle pose le compte, comme le décor de la banque
	 * (`bank\BankFixtureTest::createBankCashflow()`) : il vient de l'import du relevé.
	 */
	private function createSaleReconciled(\selling\Sale $eSale, string $date, float $amount): \bank\Cashflow {

		$eCashflow = \cash\RegisterFixtureTest::createCashflow(($amount < 0.0) ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT, $amount, 'Virement du décor', $date);
		$eCashflow['account'] = \bank\BankFixtureTest::createBankAccount();

		\bank\Cashflow::model()->select('account')->update($eCashflow);

		$fw = new \FailWatch();

		$eReconciliation = new \bank\Reconciliation(['source' => \bank\Reconciliation::SALE]);

		$eReconciliation->build(\bank\ReconciliationLib::getPropertiesCreate(), [
			'source' => \bank\Reconciliation::SALE,
			'cashflow' => $eCashflow['id'],
			'paymentMethod' => \bank\BankFixtureTest::createTransferMethod($this->eStructure)['id'],
			'sale' => $eSale['id'],
			'amount' => abs($amount),
		]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('rapprochement du décor refusé : '.json_encode($fw->get())));

		\bank\ReconciliationLib::create($eReconciliation);

		return $eCashflow;

	}

	/**
	 * Un cahier ouvert sur un mode neuf, avec ses comptes, et l'encaissement de la vente entré au cahier par ses
	 * suggestions puis validé, comme à l'écran : l'import ne prend que les lignes validées.
	 */
	private function createSaleInRegister(\selling\Sale $eSale, string $date): array {

		$eMethod = new \payment\Method([
			'structure' => $this->eStructure,
			'fqn' => NULL,
			'name' => 'Espèces du décor '.uniqid(),
			'online' => FALSE,
			'status' => \payment\Method::ACTIVE,
		]);

		\payment\MethodLib::create($eMethod);

		$eRegister = new \cash\Register([
			'paymentMethod' => $eMethod,
			'hasAccounts' => TRUE,
			'accountNumber' => \cash\RegisterFixtureTest::ACCOUNT_REGISTER,
			'bankAccountNumber' => \cash\RegisterFixtureTest::ACCOUNT_REGISTER_BANK,
		]);

		\cash\RegisterLib::create($eRegister);

		\cash\CashLib::create(new \cash\Cash([
			'register' => $eRegister,
			'date' => \cash\CashUi::getFirstDate(),
			'type' => \cash\Cash::CREDIT,
			'source' => \cash\Cash::INITIAL,
			'amountIncludingVat' => 0.0,
		]));

		// Le cahier refuse d'importer un encaissement dont un article n'a pas de compte
		// (`Cash::acceptAccountingImport()`), quelle que soit la contrepartie que l'import écrit
		$this->setItemsAccount($eSale);

		$ePayment = new \payment\Payment([
			'method' => $eMethod,
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $eSale['priceIncludingVat'],
			'paidAt' => $date,
		]);

		\payment\PaymentTransactionLib::createForTransaction(\selling\SaleLib::getById($eSale['id']), $ePayment);

		$eRegister = \cash\RegisterLib::getById($eRegister['id']);

		\cash\SuggestionLib::import($eRegister, \cash\Cash::SELL_SALE, $ePayment['id']);
		\cash\CashLib::validateUntilDate($eRegister, $date);

		$eCash = \cash\Cash::model()
			->select('id')
			->whereRegister($eRegister)
			->whereSource(\cash\Cash::SELL_SALE)
			->get();

		return [$eRegister, $eCash];

	}

	/** Une vente de 50,00 TTC, ou un retour de -50,00 : 47,39 HT à 5,5 %, ou 50,00 sans TVA. */
	private function createSaleFifty(\selling\Customer $eCustomer, float $amount, bool $hasVat): \selling\Sale {

		$amountExcludingVat = $hasVat ? 47.39 : 50.0;

		return $this->createSale($eCustomer, ($amount > 0.0) ? $amountExcludingVat : -$amountExcludingVat, $hasVat ? 5.5 : 0.0, '2026-04-10');

	}

	/** Une vente, ou un retour, de 50,00 TTC, réglée en entier sur ce mode sans opération bancaire. */
	private function createSalePaid(\selling\Customer $eCustomer, float $amount, bool $hasVat, \payment\Method $eMethod): \selling\Sale {

		$eSale = $this->createSaleFifty($eCustomer, $amount, $hasVat);

		\payment\PaymentTransactionLib::createForTransaction($eSale, new \payment\Payment([
			'method' => $eMethod,
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => '2026-04-12',
		]));

		return \selling\SaleLib::getById($eSale['id']);

	}

	/**
	 * Les lignes attendues d'un règlement, [compte, sens, montant, libellé], le débit d'abord : la trésorerie contre la
	 * contrepartie, dans le sens de l'argent. Au livre des recettes, la contrepartie est seule.
	 */
	private function getSettlementLines(string $accountingMode, float $amount, string $counterpart, string $treasury, string $descriptionTreasury, string $description): array {

		$isReceived = ($amount > 0.0);

		$lineTreasury = [$treasury, $isReceived ? \journal\Operation::DEBIT : \journal\Operation::CREDIT, 50.0, $descriptionTreasury];
		$lineCounterpart = [$counterpart, $isReceived ? \journal\Operation::CREDIT : \journal\Operation::DEBIT, 50.0, $description];

		if($accountingMode === FinancialYear::CASH_RECEIPTS) {
			return [$lineCounterpart];
		}

		return $isReceived ? [$lineTreasury, $lineCounterpart] : [$lineCounterpart, $lineTreasury];

	}

	/** Les lignes importées pour le règlement de la vente, comme `getSettlementLines()`. */
	private function readPaymentLines(\selling\Sale $eSale): array {

		$ePayment = \payment\Payment::model()
			->select(['accountingHash'])
			->whereSale($eSale)
			->get();

		if($ePayment['accountingHash'] === NULL) {
			return [];
		}

		$lines = array_values(\journal\Operation::model()
			->select(['accountNumber', 'type', 'amount', 'description'])
			->whereHash($ePayment['accountingHash'])
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => [$eOperation['accountNumber'], $eOperation['type'], $eOperation['amount'], $eOperation['description']]));

		return self::sortLines($lines);

	}

	/** Les lignes que l'export de l'exercice écrit pour la vente, comme `getSettlementLines()`, au numéro de compte sans ses zéros. */
	private function exportSale(\selling\Sale $eSale): array {

		return self::sortLines(array_map(function(array $line) {

			$isDebit = ($line[\preaccounting\FecLib::FEC_COLUMN_DEBIT] !== 0.0);

			return [
				rtrim($line[\preaccounting\FecLib::FEC_COLUMN_ACCOUNT_LABEL], '0'),
				$isDebit ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
				$line[$isDebit ? \preaccounting\FecLib::FEC_COLUMN_DEBIT : \preaccounting\FecLib::FEC_COLUMN_CREDIT],
				$line[\preaccounting\FecLib::FEC_COLUMN_DESCRIPTION],
			];

		}, $this->generateSaleExport($eSale)));

	}

	private static function sortLines(array $lines): array {

		usort($lines, fn(array $line1, array $line2) => [$line1[1] !== \journal\Operation::DEBIT, $line1[0]] <=> [$line2[1] !== \journal\Operation::DEBIT, $line2[0]]);

		return $lines;

	}

	private function setItemsAccount(\selling\Sale $eSale): void {

		// Sans le Lib : le compte d'un article est choisi à l'écran des ventes, que le décor n'a pas à traverser
		\selling\Item::model()
			->whereSale($eSale)
			->update(['accountNumber' => (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS]);

	}

	/** Les lignes d'un groupe, [compte, sens, montant], le débit d'abord : l'ordre d'écriture tient au générateur. */
	private function readGroupSorted(?string $hash): array {

		return self::sortLines($this->readGroup($hash));

	}

	/** Les comptes, à leur numéro complet, que l'export de l'exercice écrit pour la vente. */
	private function exportSaleLabels(\selling\Sale $eSale): array {
		return array_values(array_unique(array_column($this->generateSaleExport($eSale), \preaccounting\FecLib::FEC_COLUMN_ACCOUNT_LABEL)));
	}

	private function generateSaleExport(\selling\Sale $eSale): array {

		$eFinancialYear = FinancialYearLib::getById($this->eFinancialYear['id']);
		$cAccount = \account\AccountLib::deferred($this->eStructure, $eFinancialYear);
		$search = new \Search(['from' => $eFinancialYear['startDate'], 'to' => $eFinancialYear['endDate']]);

		$eSaleExported = \preaccounting\SaleLib::getForAccounting($this->eStructure, $search)->find(fn(\selling\Sale $eSaleAccounting) => $eSaleAccounting->is($eSale))->first();

		[$fecData, ] = new \preaccounting\FecSaleLib($cAccount, eStructure: $this->eStructure, eSale: $eSaleExported)->generate();

		return $fecData;

	}

	private function hasClass(array $labels, int|string $class): bool {

		return array_filter($labels, fn(string $label) => str_starts_with($label, (string)$class)) !== [];

	}

	/** Le tiers de la ligne du 108 d'un groupe. */
	private function getThirdPartyOwner(string $hash): \thirdParty\ThirdParty {

		return \journal\Operation::model()
			->select(['thirdParty'])
			->whereHash($hash)
			->whereAccountLabel('LIKE', \account\AccountSetting::OWNER_S_ACCOUNT_CLASS.'%')
			->get()['thirdParty'];

	}

	/** Les lignes de ces groupes passées à un compte de ventes, le 70. */
	private function countProductLines(array $hashes): int {

		return \journal\Operation::model()
			->whereHash('IN', $hashes)
			->whereAccountLabel('LIKE', \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'%')
			->count();

	}

	/** Une ligne saisie : la règle de TVA, posée vide, se déduit du compte comme dans le formulaire. */
	private function writeLine(string $date, string $hash, string $class, string $type, float $amount): \journal\Operation {

		return \journal\OperationLib::createFromValues([
			'vatRule' => NULL,
			'financialYear' => $this->eFinancialYear['id'],
			'accountNumber' => $class,
			'accountLabel' => \account\AccountLabelLib::pad($class),
			'date' => $date,
			'description' => 'Décor du point de clôture',
			'amount' => $amount,
			'type' => $type,
			'hash' => $hash,
		]);

	}

}
?>
