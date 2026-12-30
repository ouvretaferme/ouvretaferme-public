<?php
namespace journal;

/**
 * Le regroupement d'un achat ou d'une vente avec son règlement enregistré à une autre date, en trésorerie : ce qui prend la
 * date du règlement, ce qui ne change pas, et les cas où la TVA, une validation ou un compte l'interdisent. L'engagement et
 * le livre des recettes, où aucune date ne change, sont dans `OperationMergeRefused.t.php`.
 *
 * Les périodes de TVA sont mensuelles. Dans une méthode de refus, tous les décors sont posés avant le premier envoi.
 *
 * Lancement : dev/test package=journal file=OperationMergeDate
 */
class OperationMergeDateTest extends OperationMergeFixtureTest {

	/** Les colonnes que le regroupement peut changer sur la ligne qui prend la date du règlement. */
	private const CHANGED = ['hash', 'date', 'occurredAt', 'paymentDate', 'documentDate', 'updatedAt'];

	private const STRUCTURE_OUTSIDE = \financialYear\FinancialYearSetting::ACCRUAL_STRUCTURE_EXCLUDED[0] ?? NULL;

	public function setUp(): void {

		parent::setUp();

		// Les périodes de TVA lisent toute la structure, que la page connecte et que le décor ne charge qu'en partie
		\structure\Structure::getConnected()->merge(\structure\StructureLib::getById(static::STRUCTURE));

	}

	/** Même mois : aucune case de la déclaration ne change, quels que soient le compte de TVA et le sens. */
	public function testInTheSamePeriod(): void {

		$cases = [
			'achat payé après sa facture' => [[['601', 100.0], ['44566', 20.0]], '-03-14', '-03-21'],
			'achat payé avant sa facture' => [[['601', 100.0], ['44566', 20.0]], '-03-14', '-03-09'],
			'avoir d\'un achat' => [[['601', -100.0], ['44566', -20.0]], '-03-14', '-03-21'],
			'achat avec une TVA d\'immobilisation' => [[['606', 100.0], ['44562', 20.0]], '-03-14', '-03-21'],
			'autoliquidation' => [[['601', 100.0], ['445662', 20.0], ['4452', -20.0]], '-03-14', '-03-21'],
			'vente encaissée après' => [[['701', -100.0], ['44571', -20.0]], '-03-14', '-03-21'],
			'vente encaissée avant' => [[['701', -100.0], ['44571', -20.0]], '-03-14', '-03-09'],
			'vente avec escompte accordé' => [[['701', -100.0], ['665', 10.0]], '-03-14', '-03-21'],
			'du premier au dernier jour du mois' => [[['601', 100.0], ['44566', 20.0]], '-03-01', '-03-31'],
		];

		$this->eachVat(function(string $label, bool $hasVat) use($cases) {

			foreach($cases as $name => [$lines, $date, $paymentDate]) {

				$before = $this->getMonth('03');
				[$first, $payment] = $this->createDated($lines, $date, $paymentDate);
				$declared = $this->getMonth('03');

				$hash = $this->mergeDated($label.$name.', ', $first, $payment);

				$this->assertEquals($declared, $this->getMonth('03'), $label.$name.' : la déclaration du mois ne change pas');

				if($hasVat and $name === 'vente encaissée après') {
					$this->assertTrue($declared !== $before, 'témoin : la vente compte dans la déclaration du mois');
				}

				$this->removeGroup($hash);

			}

		});

	}

	/** D'un mois à l'autre, la déduction quitte la déclaration de l'écriture et entre dans celle du règlement, une fois. */
	public function testTheDeductionFollowsThePayment(): void {

		$cases = [
			'payé le mois suivant' => [[['601', 171.0], ['44566', 34.2]], '-03-14', '-04-21', '34,20'],
			'facturé et payé en mars, enregistré en avril' => [[['601', 171.0, ['documentDate' => self::YEAR.'-03-10']], ['44566', 34.2]], '-04-14', '-03-21', '34,20'],
			'réduit par un escompte obtenu' => [[['601', 100.0], ['44566', 20.0], ['765', -2.0], ['44566', -0.4]], '-03-14', '-04-21', '19,60'],
		];
		$names = [
			'03' => 'du 01/03/'.self::YEAR.' au 31/03/'.self::YEAR,
			'04' => 'du 01/04/'.self::YEAR.' au 30/04/'.self::YEAR,
		];

		$this->eachVat(function(string $label, bool $hasVat) use($cases, $names) {

			foreach($cases as $name => [$lines, $date, $paymentDate, $amount]) {

				$case = $label.$name.', ';
				[$month, $paymentMonth] = [substr($date, 1, 2), substr($paymentDate, 1, 2)];

				$empty = [$this->getMonth($month), $this->getMonth($paymentMonth)];

				[$first, $payment] = $this->createDated($lines, $date, $paymentDate);

				$declared = $this->getMonth($month);

				$this->assertTrue($declared !== $empty[0], $case.'témoin : la taxe est dans la déclaration de l\'écriture');
				$this->assertEquals($empty[1], $this->getMonth($paymentMonth), $case.'témoin : et pas dans celle du règlement');

				$panel = $this->readPanel([$first, $payment]);
				$sentence = 'TVA déductible de '.$amount.' € passe de la déclaration '.$names[$month].' à celle '.$names[$paymentMonth].'.';

				$this->assertEquals($hasVat, str_contains($panel, $sentence), $case.'l\'écran nomme la taxe et les deux périodes, redevable seulement ('.$panel.')');

				$hash = $this->mergeDated($case, $first, $payment);

				$this->assertEquals([$empty[0], $declared], [$this->getMonth($month), $this->getMonth($paymentMonth)], $case.'la taxe a changé de déclaration');

				$this->removeGroup($hash);

			}

			$this->mergeDated($label.'validé ensuite, ', ...$this->createDated($cases['payé le mois suivant'][0], '-03-14', '-04-21'));
			$this->assertNumbered($label);

		});

	}

	/**
	 * La TVA déductible que la CA3 de chaque mois déclare (ligne 20, case 0702), aux montants des pièces. La taxe de
	 * l'escompte obtenu suit celle de l'achat : laissée dans l'ancien mois, elle y serait seule.
	 */
	public function testTheDeductibleVatOfEachMonth(): void {

		$this->createVatYear(TRUE);

		// Le montant réglé, puis les cases de mars et d'avril, avant et après le regroupement
		$cases = [
			'achat' => [[['601', 1000.0], ['44566', 200.0]], '-03-14', '-04-21', 1200.0, [200.0, 0.0], [0.0, 200.0]],
			'achat réduit par un escompte obtenu' => [[['601', 1000.0], ['44566', 200.0], ['765', -20.0], ['44566', -4.0]], '-03-14', '-04-21', 1176.0, [196.0, 0.0], [0.0, 196.0]],
			'achat facturé et payé en mars, enregistré en avril' => [[['601', 1000.0, ['documentDate' => self::YEAR.'-03-10']], ['44566', 200.0]], '-04-14', '-03-21', 1200.0, [0.0, 200.0], [200.0, 0.0]],
		];

		foreach($cases as $name => [$lines, $date, $paymentDate, $amount, $before, $after]) {

			[$first, $payment] = $this->createDated($lines, $date, $paymentDate);
			[$id, $paymentRows] = [array_key_first($this->readRows($first)), array_values($this->readRows($payment))];

			$this->assertEquals([[Operation::CREDIT, $amount]], array_map(fn(array $row) => [$row['type'], (float)$row['amount']], $paymentRows), $name.' : le montant réglé');
			$this->assertEquals($before, $this->getDeclared('0702'), $name.' : les cases de mars et d\'avril, avant');

			$action = $this->post([$first, $payment], NULL);

			$this->assertTrue($action instanceof \ReloadAction, $name.' : regroupées ('.$this->describe($action).')');
			$this->assertEquals($after, $this->getDeclared('0702'), $name.' : les cases de mars et d\'avril, après');

			$this->removeGroup(Operation::model()->whereId($id)->getValue('hash'));

		}

	}

	/** Exonéré et au compte 60, l'achat change de déclaration dans les achats en franchise (ligne F6, case 0037), sans taxe. */
	public function testTheDutyFreePurchaseOfEachMonth(): void {

		$this->createVatYear(TRUE);

		$dutyFree = ['vatRule' => Operation::VAT_0, 'vatRate' => 0.0];

		[$first, $payment] = $this->createDated([['601', 1000.0, $dutyFree]], '-03-14', '-04-21');

		$this->assertEquals([[1000.0, 0.0], [0.0, 0.0]], [$this->getDeclared('0037'), $this->getDeclared('0702')], 'avant : l\'achat est dans la déclaration de mars, sans taxe déductible');
		$this->assertFalse(str_contains($this->readPanel([$first, $payment]), 'TVA déductible'), 'l\'écran n\'annonce aucune taxe');

		$this->mergeDated('exonéré, ', $first, $payment);

		$this->assertEquals([[0.0, 1000.0], [0.0, 0.0]], [$this->getDeclared('0037'), $this->getDeclared('0702')], 'après : il est dans celle d\'avril, une fois');
		$this->checkTransaction();

	}

	/** Une ligne de TVA qui ne dépend d'aucune autre n'entre dans aucune déclaration : la question n'en parle pas. */
	public function testTheVatThatNoDeclarationCounts(): void {

		$this->createVatYear(TRUE);

		$unlinked = ['operation' => NULL];

		$cases = [
			'une taxe sans sa ligne d\'achat' => [[['601', 1000.0], ['44566', 200.0, $unlinked]], [0.0, 0.0], [0.0, 0.0], NULL],
			'une taxe liée et une autre sans sa ligne d\'achat' => [[['601', 1000.0], ['44566', 200.0], ['44566', 50.0, $unlinked]], [200.0, 0.0], [0.0, 200.0], '200,00'],
		];

		foreach($cases as $name => [$lines, $before, $after, $amount]) {

			[$first, $payment] = $this->createDated($lines, '-03-14', '-04-21');
			$panel = $this->readPanel([$first, $payment]);

			$this->assertEquals($before, $this->getDeclared('0702'), $name.' : ce que les deux mois déclarent, avant');
			$this->assertTrue(str_contains($panel, 'La date change'), $name.' : l\'écran annonce la date');

			if($amount === NULL) {
				$this->assertFalse(str_contains($panel, 'TVA déductible'), $name.' : et aucune taxe ('.$panel.')');
			} else {
				$this->assertTrue(str_contains($panel, 'TVA déductible de '.$amount.' € passe de la déclaration'), $name.' : et la taxe liée seule ('.$panel.')');
			}

			$hash = $this->mergeDated($name.', ', $first, $payment);

			$this->assertEquals($after, $this->getDeclared('0702'), $name.' : ce que les deux mois déclarent, après');
			$this->removeGroup($hash);

		}

		$this->checkTransaction();

	}

	/** Pour chaque règle d'une ligne de TVA, la question annonce la taxe quand les déclarations la comptent, et seulement alors. */
	public function testTheVatOfEachRule(): void {

		$this->createVatYear(TRUE);

		$announced = [];

		foreach([NULL, ...Operation::model()->getPropertyEnum('vatRule')] as $rule) {

			$name = 'règle '.($rule ?? 'vide');

			[$first, $payment] = $this->createDated([['601', 1000.0], ['44566', 200.0, ['vatRule' => $rule]]], '-03-14', '-04-21');

			// Une taxe due ne change pas de période
			if(in_array($rule, [Operation::VAT_STD_COLLECTED, Operation::VAT_AUTO_LIQUIDATION], TRUE)) {
				$this->assertEquals('dateVatPeriod', OperationMergeLib::getRefusal(OperationLib::getByHashes([$first, $payment])), $name.' : la question ne s\'ouvre pas');
				$this->removeGroup($first);
				$this->removeGroup($payment);
				continue;
			}

			$panel = $this->readPanel([$first, $payment]);
			$isAnnounced = str_contains($panel, 'TVA déductible de 200,00 € passe de la déclaration');

			$this->assertEquals($isAnnounced, str_contains($panel, 'TVA déductible'), $name.' : la taxe entière, ou rien ('.$panel.')');

			$before = $this->getDeclared('0702');
			$hash = $this->mergeDated($name.', ', $first, $payment);

			$this->assertEquals(
				$isAnnounced ? [[200.0, 0.0], [0.0, 200.0]] : [[0.0, 0.0], [0.0, 0.0]],
				[$before, $this->getDeclared('0702')],
				$name.' : ce que mars et avril déclarent, avant et après'
			);

			if($isAnnounced) {
				$announced[] = $rule;
			}

			$this->removeGroup($hash);

		}

		$this->assertEquals([Operation::VAT_STD, Operation::VAT_STD_DEDUCTIBLE], $announced, 'les règles dont la taxe est annoncée');
		$this->checkTransaction();

	}

	/** La banque a une date de règlement distincte de sa date : l'achat prend l'une et l'autre, et sa TVA suit la date. */
	public function testThePaymentDateOfTheBank(): void {

		$this->eachVat(function(string $label, bool $hasVat) {

			foreach([
				'même mois' => ['-03-21', '-03-19', NULL],
				'le mois suivant' => ['-04-02', '-03-30', 'du 01/03/'.self::YEAR.' au 31/03/'.self::YEAR.' à celle du 01/04/'.self::YEAR.' au 30/04/'.self::YEAR],
			] as $name => [$dateNew, $paymentDate, $periods]) {

				$case = $label.$name.', ';
				$getNumeric = fn(string $day) => implode('/', array_reverse(explode('-', self::YEAR.$day)));

				[$first, $payment] = $this->createDated([['601', 100.0, ['paymentDate' => self::YEAR.'-03-15']], ['44566', 20.0]], '-03-14', $dateNew, ['paymentDate' => self::YEAR.$paymentDate]);
				$panel = $this->readPanel([$first, $payment]);

				$sentence = 'qui passe du 14/03/'.self::YEAR.' au '.$getNumeric($dateNew).', date de l\'écriture de banque ou de caisse. Sa date de paiement sera le '.$getNumeric($paymentDate).'. Sa date de pièce sera le 14/03/'.self::YEAR.'.';

				$this->assertTrue(str_contains($panel, $sentence), $case.'l\'écran annonce les deux dates ('.$panel.')');
				$this->assertEquals(($hasVat and $periods !== NULL), str_contains($panel, 'TVA déductible de 20,00 € passe de la déclaration '.($periods ?? '')), $case.'et la taxe qui change de mois ('.$panel.')');

				$hash = $this->mergeDated($case, $first, $payment);

				$this->assertEquals(
					array_fill(0, 3, [self::YEAR.$dateNew, self::YEAR.$dateNew, self::YEAR.$paymentDate]),
					array_map(fn(array $row) => [$row['date'], $row['occurredAt'], $row['paymentDate']], array_values($this->readRows($hash))),
					$case.'l\'achat, sa taxe et la banque ont les mêmes dates'
				);

				$this->removeGroup($hash);

			}

		});

	}

	/** Sans TVA, un achat passe d'un mois à l'autre. Une vente, seulement chez une structure qui n'est pas redevable. */
	public function testWithoutVatLine(): void {

		$this->eachVat(function(string $label, bool $hasVat) {

			$cases = [
				'achat payé le mois suivant' => [[['601', 171.0]], '-03-14', '-04-21'],
				'achat payé le mois précédent' => [[['601', 171.0]], '-03-14', '-02-21'],
				'avoir remboursé le mois suivant' => [[['601', -171.0]], '-03-14', '-04-21'],
				'achat avec escompte obtenu' => [[['601', 171.0], ['765', -5.0]], '-03-14', '-04-21'],
			];

			if($hasVat === FALSE) {
				$cases += [
					'vente encaissée le mois suivant' => [[['701', -171.0]], '-03-14', '-04-21'],
					'vente encaissée le mois précédent' => [[['701', -171.0]], '-03-14', '-02-21'],
					'vente de 9 000 €, encaissée la veille' => [[['7011', -9000.0]], '-03-11', '-03-10'],
					'achat de 4 000 €, payé le lendemain' => [[['60112', 4000.0]], '-03-12', '-03-13'],
				];
			}

			foreach($cases as $name => [$lines, $date, $paymentDate]) {
				$this->removeGroup($this->mergeDated($label.$name.', ', ...$this->createDated($lines, $date, $paymentDate)));
			}

		});

	}

	/** La pièce garde sa date. Vide, elle prend celle du groupe, sans choisir entre plusieurs. */
	public function testTheDocumentDate(): void {

		$this->eachVat(function(string $label) {

			$cases = [
				'aucune date' => [[NULL, NULL], ['-03-14', '-03-14'], 'Sa date de pièce sera le 14/03/'.self::YEAR.'.'],
				'une date' => [['-03-05', '-03-05'], ['-03-05', '-03-05'], 'Sa date de pièce reste le 05/03/'.self::YEAR.'.'],
				'une date sur une seule ligne' => [['-03-05', NULL], ['-03-05', '-03-05'], 'Sa date de pièce reste le 05/03/'.self::YEAR.'.'],
				'une date après le règlement' => [['-03-28', NULL], ['-03-28', '-03-28'], 'Sa date de pièce reste le 28/03/'.self::YEAR.'.'],
				'deux dates' => [['-03-05', '-03-06'], ['-03-05', '-03-06'], 'Ses dates de pièce ne changent pas.'],
				'deux dates et une ligne vide' => [['-03-05', '-03-06', NULL], ['-03-05', '-03-06', NULL], 'Ses dates de pièce ne changent pas.'],
			];

			$getDate = fn(?string $day) => ($day === NULL) ? NULL : self::YEAR.$day;

			foreach($cases as $name => [$before, $after, $sentence]) {

				[$first, $payment] = $this->createDated(array_map(fn(?string $day) => ['601', 50.0, ['documentDate' => $getDate($day)]], $before), '-03-14', '-03-21');

				$panel = $this->readPanel([$first, $payment]);

				$this->assertTrue(str_contains($panel, 'La date change pour « Écriture du décor », qui passe du 14/03/'.self::YEAR.' au 21/03/'.self::YEAR.', jour du règlement. '.$sentence), $label.$name.' : l\'écran l\'annonce ('.$panel.')');

				$hash = $this->mergeDated($label.$name.', ', $first, $payment);

				$this->assertEquals(
					[...array_map($getDate, $after), NULL],
					array_column($this->readRows($hash), 'documentDate'),
					$label.$name.' : la date de pièce, et celle du règlement ne change pas'
				);

				$this->removeGroup($hash);

			}

		});

	}

	/** Deux libellés changent de date : l'écran nomme les deux et accorde ses phrases. */
	public function testThePanelNamesEachDescription(): void {

		$this->createVatYear(TRUE);

		$hashes = $this->createDated([['601', 100.0, ['description' => 'Filets']], ['44566', 20.0, ['description' => 'TVA <des filets>']]], '-03-14', '-04-21');
		$panel = $this->readPanel($hashes);

		foreach([
			'Le compte, le montant, le numéro de pièce, le libellé et le tiers de chaque écriture ne changent pas.',
			'La date change pour « Filets », « TVA <des filets> », qui passent du 14/03/'.self::YEAR.' au 21/04/'.self::YEAR.', jour du règlement.',
			'Leur date de pièce sera le 14/03/'.self::YEAR.'.',
			'Leur TVA déductible de 20,00 € passe de la déclaration',
		] as $sentence) {
			$this->assertTrue(str_contains($panel, $sentence), $sentence.' ('.$panel.')');
		}

		$sameDay = [$this->createGroup([['601', 100.0]]), $this->createGroup([['512', -100.0]])];
		$this->assertFalse(str_contains($this->readPanel($sameDay), 'La date change'), 'du même jour, l\'écran ne parle pas de date');

	}

	/** La survenance et la date de règlement suivent, même déjà distinctes, et la trace garde celles que chaque écriture avait. */
	public function testTheOldDateStaysInTheLog(): void {

		$this->eachVat(function(string $label) {

			[$first, $payment] = $this->createDated([
				['601', 100.0, ['occurredAt' => self::YEAR.'-03-02', 'paymentDate' => self::YEAR.'-03-03']],
				['44566', 20.0, ['occurredAt' => self::YEAR.'-03-04']],
			], '-03-14', '-03-21');

			$ids = [$first => array_keys($this->readRows($first)), $payment => array_keys($this->readRows($payment))];
			$hash = $this->mergeDated($label, $first, $payment);

			$eLog = \securing\Log::model()
				->select(['id', 'data'])
				->whereEvent(\securing\LogSetting::EVENT_OPERATION_MERGE)
				->sort(['id' => SORT_DESC])
				->get();

			$this->assertEquals($hash, $eLog['data']['hash'], $label.'témoin : la trace de ce regroupement');
			$this->assertEquals([$first, self::YEAR.'-03-14', self::YEAR.'-03-21'], [$eLog['data']['date']['hash'], $eLog['data']['date']['from'], $eLog['data']['date']['to']], $label.'le groupe déplacé et ses deux dates');
			$this->assertEquals(array_combine($ids[$first], [self::YEAR.'-03-02', self::YEAR.'-03-04']), $eLog['data']['date']['occurredAt'], $label.'la survenance que chaque écriture avait');
			$this->assertEquals(array_combine($ids[$first], [self::YEAR.'-03-03', NULL]), $eLog['data']['date']['paymentDate'], $label.'sa date de règlement, ou aucune');
			$this->assertEquals($ids, array_column($eLog['data']['operations'], 'ids', 'hash'), $label.'avec les écritures de chaque groupe');
			$this->assertEquals(
				'Regroupement de deux groupes d\'écritures comptables, dont l\'un passe du 14/03/'.self::YEAR.' au 21/03/'.self::YEAR,
				new \securing\LogUi()->getComment(\securing\LogSetting::EVENT_OPERATION_MERGE, $eLog['data']),
				$label.'l\'historique le dit'
			);

		});

	}

	/** Le règlement rattaché à son opération bancaire : l'achat la rejoint, et le montant rapproché ne change pas. */
	public function testThePaymentKeepsItsCashflow(): void {

		$this->eachVat(function(string $label) {

			$first = $this->createGroup([['601', 171.0]], date: self::YEAR.'-03-02');
			$payment = $this->createGroup([['512', -171.0]], JournalSetting::HASH_LETTER_CASHFLOW);

			$eCashflow = $this->createLinkedCashflow(-171.0);
			$this->linkCashflow($eCashflow, $payment);

			$hash = $this->mergeDated($label, $first, $payment);

			$this->assertEquals(2, OperationCashflow::model()->whereCashflow($eCashflow)->whereHash($hash)->count(), $label.'les deux lignes sont rattachées à l\'opération bancaire');

		});

	}

	/** Entre deux périodes, seul un achat payé après sa facture peut passer, avec l'escompte obtenu qui le réduit. */
	public function testRefusedBetweenTwoPeriods(): void {

		$this->createVatYear(TRUE);

		$cases = [
			'vente avec TVA' => [[['701', -100.0], ['44571', -20.0]], '-03-14', '-04-21'],
			'vente sans TVA' => [[['701', -100.0]], '-03-14', '-04-21'],
			'vente sans TVA, encaissée avant' => [[['701', -100.0]], '-03-14', '-02-21'],
			'escompte accordé' => [[['665', 100.0]], '-03-14', '-04-21'],
			'achat avec TVA, payé avant sa facture' => [[['601', 100.0], ['44566', 20.0]], '-03-14', '-02-21'],
			'achat avec TVA, pièce datée après le règlement' => [[['601', 100.0, ['documentDate' => self::YEAR.'-04-25']], ['44566', 20.0]], '-03-14', '-04-21'],
			'achat avec TVA, pièce et écriture datées après le règlement' => [[['601', 100.0, ['documentDate' => self::YEAR.'-03-25']], ['44566', 20.0]], '-04-14', '-03-21'],
			'avoir d\'un achat avec TVA' => [[['601', -100.0], ['44566', -20.0]], '-03-14', '-04-21'],
			'achat avec un avoir, sans escompte' => [[['601', 100.0], ['44566', 20.0], ['601', -10.0], ['44566', -2.0]], '-03-14', '-04-21'],
			'achat avec un avoir et un escompte obtenu' => [[['601', 100.0], ['44566', 20.0], ['765', -2.0], ['601', -10.0], ['44566', -2.0]], '-03-14', '-04-21'],
			'escompte obtenu plus fort que l\'achat' => [[['601', 10.0], ['44566', 2.0], ['765', -50.0], ['44566', -10.0]], '-03-14', '-04-21'],
			'escompte obtenu, la taxe de l\'achat hors déclaration' => [[['601', 100.0], ['44566', 20.0, ['operation' => NULL]], ['765', -20.0], ['44566', -4.0]], '-03-14', '-04-21'],
			'escompte obtenu sans achat' => [[['765', -50.0]], '-03-14', '-04-21'],
			'achat et vente compensés' => [[['601', 100.0], ['701', -30.0]], '-03-14', '-04-21'],
			'TVA d\'immobilisation' => [[['606', 100.0], ['44562', 20.0]], '-03-14', '-04-21'],
			'achat dont une part a une TVA d\'immobilisation' => [[['601', 100.0], ['44566', 20.0], ['606', 50.0], ['44562', 10.0]], '-03-14', '-04-21'],
			'acquisition intracommunautaire' => [[['601', 100.0], ['445662', 20.0]], '-03-14', '-04-21'],
			'autoliquidation' => [[['601', 100.0, ['vatRule' => Operation::VAT_AUTO_LIQUIDATION]], ['44566', 20.0]], '-03-14', '-04-21'],
			'règle de vente sur un compte de charge' => [[['601', 100.0, ['vatRule' => Operation::VAT_STD_COLLECTED]]], '-03-14', '-04-21'],
		];

		$pairs = array_map(fn(array $case) => $this->createDated(...$case), $cases);

		foreach($pairs as $name => $hashes) {
			$this->assertRefused($name.', ', 'dateVatPeriod', $hashes);
		}

		$this->checkTransaction();

	}

	/** Une déclaration déposée ferme sa période, un brouillon non. */
	public function testRefusedOnceDeclared(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$this->createVatYear($hasVat);

			$lines = [['601', 100.0], ['44566', 20.0]];

			$pairs = [
				'la période de l\'achat' => $this->createDated($lines, '-02-14', '-03-21'),
				'la période du règlement' => $this->createDated($lines, '-04-14', '-05-21'),
				'les deux dans la période déposée' => $this->createDated($lines, '-02-14', '-02-21'),
			];
			$around = $this->createDated([['601', 171.0]], '-01-14', '-03-21');
			$draft = $this->createDated($lines, '-06-14', '-07-21');

			$this->createDeclaration('02', \vat\Declaration::DECLARED);
			$this->createDeclaration('05', \vat\Declaration::DECLARED);
			$this->createDeclaration('07', \vat\Declaration::DRAFT);

			$this->assertEquals(NULL, OperationMergeLib::getRefusal(OperationLib::getByHashes($draft)), 'un brouillon ne ferme pas sa période');
			$this->assertEquals(NULL, OperationMergeLib::getRefusal(OperationLib::getByHashes($around)), 'une période déposée entre les deux dates n\'est pas concernée');

			foreach($pairs as $name => $hashes) {
				$this->assertRefused($name.', ', 'dateVatDeclared', $hashes);
			}

			$this->checkTransaction();

		}

	}

	/** La taxe d'une facture électronique qu'une déclaration a déjà déduite ne change plus de période. */
	public function testRefusedOnceDeducted(): void {

		$this->createVatYear(TRUE);

		$lines = [['601', 100.0], ['44566', 20.0]];

		$other = $this->createDated($lines, '-03-14', '-04-21');
		$same = $this->createDated($lines, '-03-14', '-03-21');
		$untraced = $this->createDated($lines, '-03-14', '-04-21');

		$eDeclaration = $this->createDeclaration('01', \vat\Declaration::DECLARED);

		$this->createInvoicingReceived($untraced[0], 120.0);

		foreach([$other[0], $same[0]] as $hash) {

			$eDeclarationPurchase = new \vat\DeclarationPurchase([
				'declaration' => $eDeclaration,
				'invoicing' => $this->createInvoicingReceived($hash, 120.0),
				'rightOrigin' => \vat\DeclarationPurchase::BUSINESS_PROCESS,
				'rightDate' => self::YEAR.'-01-15',
				'caughtUp' => FALSE,
				'amountExcludingVat' => 100.0,
				'vat' => 20.0,
				'vatAsset' => 0.0,
			]);

			// Sans le dépôt de la déclaration, qui demanderait ses cases : le cas ne lit que la trace qu'il laisse
			\vat\DeclarationPurchase::model()->insert($eDeclarationPurchase);

		}

		$this->assertEquals(NULL, OperationMergeLib::getRefusal(OperationLib::getByHashes($same)), 'dans la même période, rien ne change');
		$this->assertEquals(NULL, OperationMergeLib::getRefusal(OperationLib::getByHashes($untraced)), 'une facture sans trace n\'empêche rien');

		$this->assertRefused('déjà déduite, ', 'dateVatDeducted', $other);
		$this->checkTransaction();

	}

	/** La structure devient redevable au 16 mars, ou cesse de l'être : l'écart entre les deux dates l'interdit, même dans un seul mois. */
	public function testRefusedWhenVatStartsOrStops(): void {

		foreach([TRUE, FALSE] as $hasVatAfter) {

			$this->createVatYear($hasVatAfter);

			$this->setVatFrom('-03-16', $hasVatAfter);

			$pairs = [
				'le règlement après' => $this->createDated([['601', 100.0]], '-03-14', '-03-21'),
				'le règlement avant' => $this->createDated([['701', -100.0]], '-03-21', '-03-14'),
				'le règlement le jour même' => $this->createDated([['601', 100.0]], '-03-15', '-03-16'),
			];
			$allowed = [
				$this->createDated([['601', 100.0]], '-03-14', '-03-15'),
				$this->createDated([['601', 100.0]], '-03-16', '-03-17'),
			];

			foreach($allowed as $hashes) {
				$this->assertEquals(NULL, OperationMergeLib::getRefusal(OperationLib::getByHashes($hashes)), 'du même côté du changement, rien ne l\'empêche');
			}

			foreach($pairs as $name => $hashes) {
				$this->assertRefused($name.', ', 'dateVatChange', $hashes);
			}

			$this->checkTransaction();

		}

	}

	/** Sans régime ni fréquence, une période n'est pas connue, mais un mois tient dans une seule : tout y est admis. */
	public function testWithoutVatSettings(): void {

		$this->createYear(TRUE, \financialYear\FinancialYear::CASH);

		$this->assertEquals([], \vat\VatLib::getAllPeriodForStructure($this->eStructure), 'témoin : aucune période n\'est connue');

		$purchase = [['601', 100.0], ['44566', 20.0]];
		$sale = [['701', -100.0], ['44571', -20.0]];

		$allowed = [
			'vente encaissée dans le mois' => [$sale, '-03-14', '-03-21'],
			'vente encaissée avant, dans le mois' => [$sale, '-03-14', '-03-09'],
			'vente du premier au dernier jour du mois' => [$sale, '-03-01', '-03-31'],
			'avoir remboursé dans le mois' => [[['601', -100.0], ['44566', -20.0]], '-03-14', '-03-21'],
			'achat payé dans le mois' => [$purchase, '-03-14', '-03-21'],
			'achat payé le mois suivant' => [$purchase, '-03-14', '-04-21'],
		];

		foreach($allowed as $name => $case) {

			$hashes = $this->createDated(...$case);

			$this->assertFalse(str_contains($this->readPanel($hashes), 'TVA déductible'), $name.' : aucune période à nommer');
			$this->removeGroup($this->mergeDated($name.', ', ...$hashes));

		}

		$refused = [
			'vente encaissée le mois suivant' => [$sale, '-03-14', '-04-21'],
			'vente du dernier jour du mois, encaissée le lendemain' => [$sale, '-03-31', '-04-01'],
			'achat payé avant sa facture, le mois précédent' => [$purchase, '-03-01', '-02-28'],
		];
		$pairs = array_map(fn(array $case) => $this->createDated(...$case), $refused);

		foreach($pairs as $name => $hashes) {
			$this->assertRefused($name.', ', 'dateVatSettings', $hashes);
		}

		$this->checkTransaction();

	}

	/**
	 * La date limite d'une déclaration mensuelle est lue dans le nom, l'adresse et le SIRET de la structure. Sans eux, un
	 * changement de mois est refusé, même d'un achat, dont la question ne pourrait pas annoncer la TVA. Un même mois reste
	 * admis, et l'achat passe une fois que la structure les a donnés.
	 */
	public function testWithoutLegalInfo(): void {

		$purchase = [['601', 100.0], ['44566', 20.0]];
		$sale = [['701', -100.0], ['44571', -20.0]];

		$eStructure = \structure\Structure::getConnected();
		$known = $eStructure->extracts(['isLegal', 'legalName', 'legalPostcode', 'siret']);

		$this->assertFalse(in_array(NULL, $known, TRUE), 'témoin : la structure a tout donné');

		$cases = [
			'sans code postal' => ['legalPostcode' => NULL],
			'sans nom' => ['legalName' => NULL],
			'à Paris, sans SIRET' => ['legalPostcode' => '75011', 'siret' => NULL],
			'sans existence juridique ni nom' => ['isLegal' => FALSE, 'legalName' => NULL],
		];

		try {

			foreach($cases as $name => $missing) {

				$this->createVatYear(TRUE);

				$purchaseHashes = $this->createDated($purchase, '-03-14', '-04-21');
				$saleHashes = $this->createDated($sale, '-03-14', '-04-21');
				$monthHashes = $this->createDated($sale, '-03-14', '-03-21');

				$eStructure->merge($missing);

				$this->assertRefused($name.', achat payé le mois suivant, ', 'dateVatSettings', $purchaseHashes);
				$this->assertRefused($name.', vente encaissée le mois suivant, ', 'dateVatSettings', $saleHashes);
				$this->assertEquals(['/exercice/'.$this->eFinancialYear['id'].'/etats-financiers/#vat-settings-step'], $this->readRefusalLinks($saleHashes), $name.' : le message mène à la synthèse de l\'exercice, qui les demande');
				$this->mergeDated($name.', vente encaissée dans le mois, ', ...$monthHashes);

				$eStructure->merge($known);

				$this->assertTrue(str_contains($this->readPanel($purchaseHashes), 'TVA déductible de 20,00 €'), $name.', puis donné : la question annonce la TVA');
				$this->mergeDated($name.', puis donné, achat payé le mois suivant, ', ...$purchaseHashes);
				$this->assertEquals('dateVatPeriod', OperationMergeLib::getRefusal(OperationLib::getByHashes($saleHashes)), $name.', puis donné : la vente garde sa période');

			}

		} finally {
			$eStructure->merge($known);
		}

	}

	/** Une déclaration annuelle ne lit pas l'adresse, et sans régime aucune période n'existe : rien n'est refusé faute d'adresse. */
	public function testWithoutLegalInfoNorMonth(): void {

		$eStructure = \structure\Structure::getConnected();
		$known = $eStructure->extracts(['legalName', 'legalPostcode']);

		$purchase = [['601', 100.0], ['44566', 20.0]];
		$sale = [['701', -100.0], ['44571', -20.0]];

		$cases = [
			'annuelle' => [['vatSystem' => \financialYear\FinancialYear::REEL_SIMPLIFIE, 'vatFrequency' => \financialYear\FinancialYear::ANNUALLY], [$purchase, $sale]],
			'sans régime' => [['vatSystem' => NULL, 'vatFrequency' => NULL], [$purchase]],
		];

		try {

			foreach($cases as $name => [$values, $allowed]) {

				$this->createVatYear(TRUE);

				\financialYear\FinancialYear::model()
					->whereId($this->eFinancialYear)
					->update($values);

				\financialYear\FinancialYearLib::deleteCache($this->eStructure);

				$eStructure->merge(['legalName' => NULL, 'legalPostcode' => NULL]);

				foreach($allowed as $lines) {
					$this->mergeDated($name.', '.$lines[0][0].', ', ...$this->createDated($lines, '-03-14', '-04-21'));
				}

				$eStructure->merge($known);

			}

		} finally {
			$eStructure->merge($known);
		}

	}

	/**
	 * Quand les exercices vont de septembre à août, une vente de septembre suit l'exercice qui contient le 1er janvier, celui
	 * d'avant. Le message mène à cet exercice tant que son régime peut être indiqué, demande de le rouvrir s'il est clôturé, et
	 * n'a aucun lien quand la réouverture est refusée.
	 */
	public function testVatSettingsOfThePreviousYear(): void {

		$eFinancialYearPrevious = $this->createOffsetYears();

		$sale = [['701', -100.0], ['44571', -20.0]];
		$hashes = $this->createDated($sale, '-09-14', '-10-21');

		// Livrée en janvier, encaissée en décembre : seul le règlement est dans l'année que l'exercice d'avant déclare
		$earlyHashes = $this->createDated($sale, '-12-14', '-12-21');
		$this->setRows($earlyHashes[0], ['date' => (self::YEAR + 1).'-01-14']);

		// L'inverse : seule la livraison y est
		$lateHashes = $this->createDated($sale, '-12-14', '-12-21');
		$this->setRows($lateHashes[1], ['date' => (self::YEAR + 1).'-01-14']);

		$url = '/exercice/'.$eFinancialYearPrevious['id'].'/etats-financiers/';

		$monthly = ['vatSystem' => \financialYear\FinancialYear::REEL_NORMAL, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY];
		$open = ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL];
		$closed = ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => \Clock::date()];

		$cases = [
			'ouvert' => ['dateVatSettings', [$url.'#vat-settings-step'], $open, $monthly],
			'ouvert, et le suivant sans régime non plus' => ['dateVatSettings', [$url.'#vat-settings-step'], $open, ['vatSystem' => NULL, 'vatFrequency' => NULL]],
			'clôturé, et le suivant a son bilan d\'ouverture' => ['dateVatMissing', [], $closed, $monthly + ['openDate' => \Clock::date()]],
			'clôturé' => ['dateVatReopen', [$url], $closed, $monthly + ['openDate' => NULL]],
		];

		foreach($cases as $name => [$fail, $links, $previous, $values]) {

			$this->setYear($eFinancialYearPrevious, $previous);
			$this->setYear($this->eFinancialYear, $values);

			foreach(['encaissée dans l\'année' => $hashes, 'encaissée l\'année suivante' => $lateHashes, 'encaissée l\'année d\'avant' => $earlyHashes] as $when => $saleHashes) {
				$this->assertRefused($name.', vente '.$when.', ', $fail, $saleHashes);
				$this->assertEquals($links, $this->readRefusalLinks($saleHashes), $name.', vente '.$when.' : le lien mène à l\'exercice à qui le régime manque, quand il peut le recevoir');
				$this->assertEquals($previous === $closed, str_contains($this->readRefusal($saleHashes), 'a été clôturé sans que son régime de TVA soit indiqué'), $name.', vente '.$when.' : le message dit la clôture, et seulement elle');
			}

		}

		$this->checkTransaction();

		\financialYear\FinancialYearLib::reopen(\financialYear\FinancialYearLib::getById($eFinancialYearPrevious['id']));

		$this->assertRefused('rouvert, ', 'dateVatSettings', $hashes);

		$eFinancialYearReopened = \financialYear\FinancialYearLib::prepareForVatSettings($this->eStructure, \financialYear\FinancialYearLib::getById($eFinancialYearPrevious['id']));

		$this->assertTrue($eFinancialYearReopened->acceptUpdateVat(), 'rouvert : son régime peut être indiqué');
		$this->assertTrue(str_contains(new \vat\VatUi()->getVatSettingsStep($this->eStructure, $eFinancialYearReopened), ' id="vat-settings-step"'), 'l\'ancre du lien est sur la carte qui demande le régime');
		$this->assertTrue(str_contains(new \vat\VatUi()->getLegalStep($this->eStructure), ' id="vat-settings-step"'), 'et sur celle qui demande les informations légales');

		foreach([$eFinancialYearPrevious, $this->eFinancialYear] as $eFinancialYear) {
			$this->setYear($eFinancialYear, ['vatSystem' => \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, 'vatFrequency' => \financialYear\FinancialYear::ANNUALLY, 'vatOptionFinancialYear' => FALSE]);
		}

		$this->mergeDated('régime indiqué, à l\'année, ', ...$hashes);

	}

	/** La structure devient redevable en septembre, à l'ouverture de son exercice : celui d'avant ne peut recevoir aucun régime, ouvert ou rouvert. */
	public function testThePreviousYearWithoutVat(): void {

		$eFinancialYearPrevious = $this->createOffsetYears();
		$this->setVatFrom('-09-01', TRUE);

		$hashes = $this->createDated([['701', -100.0], ['44571', -20.0]], '-09-14', '-10-21');

		$cases = [
			'ouvert' => ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL],
			'clôturé' => ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => \Clock::date()],
		];

		foreach($cases as $name => $values) {

			$this->setYear($eFinancialYearPrevious, $values);

			$this->assertRefused($name.', ', 'dateVatMissing', $hashes);
			$this->assertEquals([], $this->readRefusalLinks($hashes), $name.' : aucun lien, le régime ne peut pas être indiqué');
			$this->assertEquals($name === 'clôturé', str_contains($this->readRefusal($hashes), 'a été clôturé'), $name.' : le message ne dit la clôture que d\'un exercice clôturé');

		}

		$this->checkTransaction();

	}

	/** Le premier exercice de la structure s'ouvre en septembre : aucun ne contient le 1er janvier, et c'est à lui que le régime manque. */
	public function testVatSettingsOfTheFirstYear(): void {

		$this->createYear(TRUE, \financialYear\FinancialYear::CASH, self::YEAR.'-09-01', (self::YEAR + 1).'-08-31');
		$this->setYear($this->eFinancialYear, ['vatSystem' => NULL, 'vatFrequency' => NULL]);

		$hashes = $this->createDated([['701', -100.0], ['44571', -20.0]], '-09-14', '-10-21');

		$this->assertRefused('premier exercice, ', 'dateVatSettings', $hashes);
		$this->assertEquals(['/exercice/'.$this->eFinancialYear['id'].'/etats-financiers/#vat-settings-step'], $this->readRefusalLinks($hashes), 'le lien mène au premier exercice');

	}

	/** Le message dit ce qui arrête la personne : le règlement qui manque, le second, ses deux dates, ou le compte en cause. */
	public function testTheMessageNamesWhatStops(): void {

		$this->createVatYear(FALSE);

		$cases = [
			'aucun règlement' => ['aucune n\'est en banque ou en caisse', [['601', 171.0]], [['108', -171.0]]],
			'deux règlements' => ['chaque groupe a une écriture de banque ou de caisse', [['601', 171.0], ['512', -71.0]], [['512', -100.0]]],
			'un règlement à deux dates' => ['Le règlement est enregistré à plusieurs dates', [['601', 171.0]], [['512', -100.0], ['512', -71.0, ['date' => self::YEAR.'-03-12']]]],
			'une immobilisation' => ['21500000', [['215', 171.0]], [['512', -171.0]]],
			'une part privée' => ['10800000', [['601', 100.0], ['108', 71.0]], [['512', -171.0]]],
			'une TVA seule' => ['44566000', [['44566', 171.0]], [['512', -171.0]]],
		];

		foreach($cases as $name => [$expected, $lines, $payment]) {

			$message = $this->readRefusal([$this->createGroup($lines), $this->createGroup($payment, date: self::YEAR.'-03-11')]);

			$this->assertTrue(str_contains($message, $expected), $name.' : « '.$message.' »');

		}

	}

	/**
	 * Un exercice à l'engagement garde deux groupes d'écritures. Une structure exclue de l'engagement
	 * (`FinancialYearSetting::ACCRUAL_STRUCTURE_EXCLUDED`) tient le sien en trésorerie : l'achat y prend la date, la date de
	 * règlement et le moyen de paiement de la banque.
	 */
	public function testAccrualExcluded(): void {

		$this->createYear(TRUE, \financialYear\FinancialYear::ACCRUAL);

		$paymentDate = self::YEAR.'-03-21';
		$eMethod = $this->getMethod();
		$hashes = $this->createDated([['601', 100.0], ['44566', 20.0]], '-03-14', '-03-21', ['paymentMethod' => $eMethod['id']]);
		$ids = [...array_keys($this->readRows($hashes[0])), ...array_keys($this->readRows($hashes[1]))];

		$this->assertEquals('dateAccrual', OperationMergeLib::getRefusal(OperationLib::getByHashes($hashes)), 'à l\'engagement, la facture et son règlement restent deux groupes');

		// La copie publique du dépôt reçoit la liste vide (`#[\ClosedSource]`) : sans structure exclue, la porte n'a pas de côté fermé
		if(self::STRUCTURE_OUTSIDE === NULL) {
			$this->assertTrue(new \structure\Structure(['id' => $this->eStructure['id'] + 1])->acceptAccrual(), 'sans structure exclue, toute structure passe la porte');
			return;
		}

		$eStructure = \structure\Structure::getConnected();

		// Par le Lib : la page rouvrirait la structure du décor
		$eStructureOutside = clone $eStructure;
		$eStructureOutside['id'] = self::STRUCTURE_OUTSIDE;

		\structure\Structure::setConnected($eStructureOutside);

		try {

			$cOperation = OperationLib::getByHashes($hashes);

			$this->assertEquals(NULL, OperationMergeLib::getRefusal($cOperation), 'une structure exclue regroupe comme en trésorerie');

			OperationMergeLib::merge($cOperation, new JournalCode(), OperationMergeLib::getFingerprint($cOperation, OperationMergeDateLib::getChange($cOperation)));

		} finally {
			\structure\Structure::setConnected($eStructure);
		}

		$rows = $this->readRows(Operation::model()->whereId($ids[0])->getValue('hash'));

		$this->assertEquals($ids, array_keys($rows), 'les mêmes lignes, sous un seul hash');
		$this->assertEquals(
			array_fill(0, 3, [$paymentDate, $paymentDate, $eMethod['id']]),
			array_map(fn(array $row) => [$row['date'], $row['paymentDate'], $row['paymentMethod']], array_values($rows)),
			'l\'achat, sa taxe et la banque ont la même date et le même règlement'
		);

	}

	/** Dans un même mois et sans régime ni fréquence, ce qui ferme les écritures les ferme toujours. */
	public function testClosedInTheSameMonthWithoutVatSettings(): void {

		$cases = [
			'exercice clos' => ['financialYear', function(): void {

				\financialYear\FinancialYear::model()
					->whereId($this->eFinancialYear)
					->update(['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => \Clock::date()]);

				\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			}],
			'écriture validée le jour du règlement' => ['dateValidated', fn() => $this->setRows($this->createGroup([['601', 5.0], ['512', -5.0]], date: self::YEAR.'-03-21'), ['number' => 990001])],
			'redevable à partir du 16 mars' => ['dateVatChange', fn() => $this->setVatFrom('-03-16', TRUE)],
			'déclaration déposée' => ['dateVatDeclared', fn() => $this->createDeclaration('03', \vat\Declaration::DECLARED)],
		];

		foreach($cases as $name => [$fail, $close]) {

			$this->createYear(TRUE, \financialYear\FinancialYear::CASH);

			$hashes = $this->createDated([['701', -100.0], ['44571', -20.0]], '-03-14', '-03-21');

			$this->assertEquals(NULL, OperationMergeLib::getRefusal(OperationLib::getByHashes($hashes)), $name.', témoin : avant, rien ne l\'empêche');

			$close();

			$this->assertRefused($name.', ', $fail, $hashes);
			$this->checkTransaction();

		}

	}

	/** La structure n'a pas encore dit si elle est redevable : elle peut l'être, et ses ventes ne changent pas de mois. */
	public function testWithoutVatAnswer(): void {

		$purchase = [['601', 100.0], ['44566', 20.0]];
		$sale = [['701', -100.0], ['44571', -20.0]];

		foreach(['régime et fréquence indiqués, ' => TRUE, 'sans régime ni fréquence, ' => FALSE] as $label => $hasVatSettings) {

			if($hasVatSettings) {
				$this->createVatYear(FALSE);
			} else {
				$this->createYear(FALSE, \financialYear\FinancialYear::CASH);
			}

			$this->removeVatAnswer();

			$this->assertEquals($hasVatSettings, \vat\VatLib::getAllPeriodForStructure($this->eStructure) !== [], $label.'témoin : les périodes');

			$allowed = [
				'vente encaissée dans le mois' => [$sale, '-03-14', '-03-21'],
				'achat payé avant sa facture, dans le mois' => [$purchase, '-03-14', '-03-09'],
				'achat payé le mois suivant' => [$purchase, '-03-14', '-04-21'],
				'achat sans taxe, payé le mois précédent' => [[['601', 100.0]], '-03-14', '-02-21'],
			];

			foreach($allowed as $name => $case) {

				$hashes = $this->createDated(...$case);
				$panel = $this->readPanel($hashes);

				$this->assertTrue(str_contains($panel, 'La date change'), $label.$name.' : l\'écran annonce la date');
				$this->assertFalse(str_contains($panel, 'TVA déductible'), $label.$name.' : mais aucune déclaration ('.$panel.')');

				$this->removeGroup($this->mergeDated($label.$name.', ', ...$hashes));

			}

			$refused = [
				'vente encaissée le mois suivant' => [$sale, '-03-14', '-04-21'],
				'vente sans taxe, encaissée le mois précédent' => [[['701', -100.0]], '-03-14', '-02-21'],
				'vente du dernier jour du mois, encaissée le lendemain' => [$sale, '-03-31', '-04-01'],
				'achat payé avant sa facture, le mois précédent' => [$purchase, '-03-14', '-02-21'],
				'avoir remboursé le mois suivant' => [[['601', -100.0], ['44566', -20.0]], '-03-14', '-04-21'],
			];
			$pairs = array_map(fn(array $case) => $this->createDated(...$case), $refused);

			foreach($pairs as $name => $hashes) {
				$this->assertRefused($label.$name.', ', 'dateVatAnswer', $hashes);
			}

			$this->checkTransaction();

		}

	}

	/** La première réponse vaut à partir du 16 mars : la structure n'a rien dit des jours d'avant, dans le même mois non plus. */
	public function testTheFirstVatAnswerBetweenTheDates(): void {

		foreach([TRUE, FALSE] as $hasVatAfter) {

			$this->createVatYear($hasVatAfter);
			$this->addVatAnswer('-03-16', $hasVatAfter);

			$pairs = [
				'le règlement après' => $this->createDated([['601', 100.0]], '-03-14', '-03-21'),
				'le règlement avant' => $this->createDated([['701', -100.0]], '-03-21', '-03-14'),
				'le règlement le jour même' => $this->createDated([['601', 100.0]], '-03-15', '-03-16'),
				'le règlement le mois suivant' => $this->createDated([['601', 100.0], ['44566', 20.0]], '-03-14', '-04-21'),
			];
			$allowed = [
				$this->createDated([['701', -100.0]], '-03-14', '-03-15'),
				$this->createDated([['701', -100.0]], '-03-16', '-03-17'),
			];

			foreach($allowed as $hashes) {
				$this->assertEquals(NULL, OperationMergeLib::getRefusal(OperationLib::getByHashes($hashes)), 'du même côté de la réponse, rien ne l\'empêche');
			}

			foreach($pairs as $name => $hashes) {
				$this->assertRefused($name.', ', 'dateVatAnswer', $hashes);
			}

			$this->checkTransaction();

		}

	}

	/** Le panneau d'une de ces écritures pose la question que le refus demande. Non redevable, la structure regroupe ensuite sa vente. */
	public function testTheVatAnswerIsGivenOnTheEntry(): void {

		foreach([FALSE, TRUE] as $hasVat) {

			$label = $hasVat ? 'redevable, ' : 'non redevable, ';

			$this->createVatYear(FALSE);
			$this->removeVatAnswer();

			$hashes = $this->createDated([['701', -100.0], ['44571', -20.0]], '-03-14', '-04-21');

			$this->assertEquals('dateVatAnswer', OperationMergeLib::getRefusal(OperationLib::getByHashes($hashes)), $label.'témoin : sans réponse, la vente est refusée');

			$opened = $this->runPage('update', 'GET', ['id' => (string)array_key_first($this->readRows($hashes[0]))]);

			$this->assertTrue($opened instanceof \ViewAction, $label.'le panneau s\'ouvre ('.$this->describe($opened).')');
			$this->assertEquals('operationUpdate', new \ReflectionProperty(\ViewAction::class, 'data')->getValue($opened)->gesture ?? NULL, $label.'il pose la question');

			$answered = $this->runPage('doUpdate', 'POST', ['id' => (string)$this->eFinancialYear['id'], 'hasVat' => $hasVat ? '1' : '0'], 'financialYear/hasVat');

			$this->assertTrue($answered instanceof \ReloadLayerAction, $label.'la réponse est enregistrée ('.$this->describe($answered).')');

			if($hasVat) {
				$this->assertEquals('dateVatPeriod', OperationMergeLib::getRefusal(OperationLib::getByHashes($hashes)), $label.'la vente ne change pas de période');
			} else {
				$this->mergeDated($label, ...$hashes);
			}

			$this->checkTransaction();

		}

	}

	/** Un produit divers ou une subvention ne change pas de mois par le regroupement : sa date se change d'abord sur l'écriture. */
	public function testAnotherIncomeIsMovedOnTheEntry(): void {

		$this->eachVat(function(string $label, bool $hasVat) {

			foreach(['un produit divers' => '758', 'une subvention' => '741'] as $name => $account) {

				$case = $label.$name.', ';
				$hashes = $this->createDated([[$account, -100.0, ['vatRule' => Operation::VAT_HC, 'vatRate' => 0.0]]], '-03-14', '-04-21');

				$this->assertEquals($hasVat ? 'dateVatPeriod' : NULL, OperationMergeLib::getRefusal(OperationLib::getByHashes($hashes)), $case.'d\'un mois à l\'autre');

				$sent = $this->updateDate($hashes[0], '-04-21');

				$this->assertFalse($sent instanceof \FailAction, $case.'sa date se change ('.$this->describe($sent).')');
				$this->assertEquals([self::YEAR.'-04-21'], array_column($this->readRows($hashes[0]), 'date'), $case.'le groupe est à la date du règlement');

				$action = $this->post($hashes, NULL);

				$this->assertTrue($action instanceof \ReloadAction, $case.'puis il se regroupe ('.$this->describe($action).')');

			}

		});

	}

	/** La date du règlement est dans la partie de l'exercice déjà validée, sa borne comprise. */
	public function testRefusedInAValidatedPeriod(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$this->createVatYear($hasVat);

			$pairs = [
				'avant la dernière validation' => $this->createDated([['601', 171.0]], '-03-20', '-03-14'),
				'le jour de la dernière validation' => $this->createDated([['601', 171.0]], '-03-20', '-03-15'),
			];
			$after = $this->createDated([['601', 171.0]], '-03-10', '-03-16');

			$this->setRows($this->createGroup([['601', 5.0], ['512', -5.0]], date: self::YEAR.'-03-15'), ['number' => 990001]);

			$this->assertEquals(NULL, OperationMergeLib::getRefusal(OperationLib::getByHashes($after)), 'le lendemain, rien ne l\'empêche');

			foreach($pairs as $name => $hashes) {
				$this->assertRefused($name.', ', 'dateValidated', $hashes);
			}

			$this->checkTransaction();

		}

	}

	/** Une ligne lettrée d'un côté ou de l'autre. */
	public function testRefusedWhenLettered(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$this->createVatYear($hasVat);

			foreach([0, 1] as $position) {
				$pairs[$position] = $this->createDated([['601', 171.0]], '-03-14', '-03-21');
				$this->setRows($pairs[$position][$position], ['lettering' => 'AB']);
			}

			foreach($pairs as $hashes) {
				$this->assertRefused('lettrée, ', 'dateLettering', $hashes);
			}

			$this->checkTransaction();

		}

	}

	/** Entre la question et l'envoi, une écriture que son tableau montre a changé, sans que rien d'autre ne change à ce qu'elle annonce. */
	public function testTheEntriesChangedSinceTheQuestion(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$this->createVatYear($hasVat);

			$eJournalCode = JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_BUY);
			$eThirdParty = $this->createThirdPartyByName('Tiers du décor '.uniqid());

			$getChange = fn(array $values, int $position = 0) => fn(array $hashes) => $this->setRows($hashes[$position], $values);
			$setFirst = fn(string $hash, array $values) => Operation::model()->whereId(array_key_first($this->readRows($hash)))->update($values);

			$changes = [
				'le compte de l\'achat' => fn(array $hashes) => $setFirst($hashes[0], ['accountLabel' => \account\AccountLabelLib::pad('602')]),
				'le numéro de pièce' => $getChange(['document' => 'AUTRE-PIECE']),
				'le libellé du règlement' => $getChange(['description' => 'Un autre règlement'], 1),
				'le tiers' => $getChange(['thirdParty' => $eThirdParty]),
				'le journal de l\'achat' => $getChange(['journalCode' => $eJournalCode]),
				'le journal du règlement' => $getChange(['journalCode' => $eJournalCode], 1),
				'les deux montants, sans la taxe' => function(array $hashes) use($setFirst): void {
					$setFirst($hashes[0], ['amount' => 110.0]);
					$setFirst($hashes[1], ['amount' => 130.0]);
				},
				'le sens des deux groupes' => function(array $hashes): void {
					$this->setRows($hashes[0], ['type' => Operation::CREDIT]);
					$this->setRows($hashes[1], ['type' => Operation::DEBIT]);
				},
			];

			$sent = [];

			foreach(['à deux dates' => '-03-21', 'le même jour' => '-03-14'] as $dates => $paymentDate) {

				foreach($changes as $name => $change) {

					$hashes = $this->createDated([['601', 100.0], ['44566', 20.0]], '-03-14', $paymentDate);
					$fingerprint = $this->readFingerprint($hashes);

					$change($hashes);

					$sent[$name.', '.$dates] = [$hashes, $fingerprint, NULL];

				}

			}

			// Sans ligne de banque, la question demande le journal : le changement se dit seul, avec ou sans choix
			foreach(['le journal choisi' => JournalSetting::JOURNAL_CODE_OD, 'aucun journal choisi' => NULL] as $name => $journal) {

				$hashes = [
					$this->createGroup([['601', 171.0]], journal: JournalSetting::JOURNAL_CODE_BUY),
					$this->createGroup([['108', -171.0]], journal: JournalSetting::JOURNAL_CODE_OD),
				];
				$fingerprint = $this->readFingerprint($hashes);

				$this->setRows($hashes[0], ['journalCode' => JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_SELL)]);

				$sent[$name] = [$hashes, $fingerprint, $journal];

			}

			$before = $this->readYear();

			foreach($sent as $name => [$hashes, $fingerprint, $journal]) {
				$this->assertTrue($fingerprint !== NULL, $name.', témoin : la question s\'est ouverte');
				$this->assertEquals('Operation::changed', $this->describe($this->send($hashes, $journal, $fingerprint)), $name.' : refusées');
			}

			$this->assertEquals($before, $this->readYear(), 'aucun refus n\'a rien écrit');
			$this->checkTransaction();

		}

	}

	/** Entre la question et l'envoi, ce qu'elle annonce a changé : l'envoi est refusé, et rien n'est écrit. */
	public function testChangedSinceTheQuestion(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$this->createVatYear($hasVat);

			$getChange = fn(array $values, int $position = 0) => fn(array $hashes) => $this->setRows($hashes[$position], $values);

			// Une seule des choses annoncées change à la fois, sauf dans l'achat d'un autre mois et les deux du même jour
			$changes = [
				'la date du règlement' => $getChange(['date' => self::YEAR.'-04-20'], 1),
				'la date de règlement de la banque' => $getChange(['paymentDate' => self::YEAR.'-04-19'], 1),
				'la date de l\'achat' => $getChange(['date' => self::YEAR.'-03-13']),
				'la date de pièce' => $getChange(['documentDate' => self::YEAR.'-03-05']),
				'la date de pièce, effacée' => $getChange(['documentDate' => NULL]),
				'le libellé' => $getChange(['description' => 'Un autre achat']),
				'l\'achat d\'un autre mois' => $getChange(['date' => self::YEAR.'-02-10', 'documentDate' => self::YEAR.'-02-05']),
				'les deux du même jour' => $getChange(['date' => self::YEAR.'-03-14'], 1),
			];

			if($hasVat) {
				$changes['le montant de la taxe'] = function(array $hashes): void {
					[$purchase, $vat] = array_keys($this->readRows($hashes[0]));
					Operation::model()->whereId($purchase)->update(['amount' => 110.0]);
					Operation::model()->whereId($vat)->update(['amount' => 10.0]);
				};
			}

			$dates = ['documentDate' => self::YEAR.'-03-14'];
			$pairs = array_map(fn() => $this->createDated([['601', 100.0, $dates], ['44566', 20.0, $dates]], '-03-14', '-04-21', ['paymentDate' => self::YEAR.'-04-21']), $changes);
			$fingerprints = array_map($this->readFingerprint(...), $pairs);

			foreach($changes as $name => $change) {
				$change($pairs[$name]);
			}

			$sameDay = [$this->createGroup([['601', 171.0]]), $this->createGroup([['512', -171.0]])];
			$dated = $this->createDated([['601', 100.0], ['44566', 20.0]], '-03-14', '-04-21');
			$fingerprint = $this->readFingerprint($dated);

			$declared = $this->createDated([['601', 171.0]], '-05-14', '-05-21');
			$declaredFingerprint = $this->readFingerprint($declared);
			$cOperationDeclared = OperationLib::getByHashes($declared);

			$this->createDeclaration('05', \vat\Declaration::DECLARED);

			$before = $this->readYear();

			foreach($pairs as $name => $hashes) {
				$this->assertEquals('Operation::changed', $this->describe($this->send($hashes, NULL, $fingerprints[$name])), $name.' : refusées');
			}

			$sent = [
				'aucune empreinte' => [$dated, NULL],
				'une valeur vide' => [$dated, ''],
				'un tableau' => [$dated, [$fingerprint]],
				'la date du règlement à la place' => [$dated, self::YEAR.'-04-21'],
				'une valeur mal écrite' => [$dated, mb_strtoupper($fingerprint).'0'],
				'l\'empreinte d\'une autre question' => [$dated, $declaredFingerprint],
				'deux groupes du même jour, sans empreinte' => [$sameDay, NULL],
				'deux groupes du même jour, l\'empreinte d\'une autre question' => [$sameDay, $fingerprint],
			];

			foreach($sent as $name => [$hashes, $value]) {
				$this->assertEquals('Operation::changed', $this->describe($this->send($hashes, NULL, $value)), $name.' : refusées');
			}

			$fails = [];

			try {
				OperationMergeLib::merge($cOperationDeclared, new JournalCode(), $declaredFingerprint);
			} catch(\FailAction $action) {
				$fails = array_column($action->getFailWatch()->get(), 1);
			}

			$this->assertEquals(['Operation::merge.dateVatDeclared'], $fails, 'déposée depuis la lecture, le refus');
			$this->assertEquals($before, $this->readYear(), 'aucun refus n\'a rien écrit');

			$this->checkTransaction();

		}

	}

	/** La fréquence change entre la question et l'envoi : la taxe irait du premier trimestre au deuxième, et non de mars à avril. */
	public function testThePeriodsChangedSinceTheQuestion(): void {

		$this->createVatYear(TRUE);

		$hashes = $this->createDated([['601', 100.0], ['44566', 20.0]], '-03-14', '-04-21');
		$fingerprint = $this->readFingerprint($hashes);

		\financialYear\FinancialYear::model()
			->whereId($this->eFinancialYear)
			->update(['vatFrequency' => \financialYear\FinancialYear::QUARTERLY]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertTrue(str_contains($this->readPanel($hashes), 'de la déclaration du 01/01/'.self::YEAR.' au 31/03/'.self::YEAR.' à celle du 01/04/'.self::YEAR.' au 30/06/'.self::YEAR), 'témoin : la question annonce maintenant les trimestres');

		$before = $this->readYear();

		$this->assertEquals('Operation::changed', $this->describe($this->send($hashes, NULL, $fingerprint)), 'refusées');
		$this->assertEquals($before, $this->readYear(), 'rien n\'est écrit');
		$this->checkTransaction();

	}

	/** La structure devient redevable ce jour-là, ou cesse de l'être. */
	private function setVatFrom(string $day, bool $hasVatAfter): void {

		$this->addVatAnswer('-01-01', $hasVatAfter === FALSE);
		$this->addVatAnswer($day, $hasVatAfter);

	}

	private function addVatAnswer(string $day, bool $hasVat): void {

		$this->checkTransaction();

		$eConfigurationHistory = new \structure\ConfigurationHistory([
			'structure' => $this->eStructure,
			'field' => 'hasVat',
			'value' => ['hasVat' => $hasVat],
			'effectiveAt' => self::YEAR.$day,
		]);

		\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** La structure n'a jamais dit si elle est redevable de la TVA. */
	private function removeVatAnswer(): void {

		$this->checkTransaction();

		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => NULL]);
		\structure\ConfigurationLib::forget($this->eStructure);

		$this->assertEquals(NULL, \structure\ConfigurationLib::getConfigurationForDate($this->eStructure, 'hasVat', self::DATE), 'témoin : la structure n\'a pas répondu');

	}

	/** Ce que le panneau de l'écriture envoie quand seule sa date change. */
	private function updateDate(string $hash, string $date): \Action {

		$this->checkTransaction();

		$input = ['financialYear' => (string)$this->eFinancialYear['id'], 'hash' => $hash];

		foreach(OperationLib::getByHash($hash) as $eOperation) {

			$input['journalCode'] = (string)$eOperation['journalCode']['id'];

			foreach([
				'id' => $eOperation['id'], 'date' => self::YEAR.$date, 'accountNumber' => $eOperation['accountNumber'], 'accountLabel' => $eOperation['accountLabel'],
				'description' => $eOperation['description'], 'type' => $eOperation['type'], 'amount' => $eOperation['amount'],
				'vatRule' => $eOperation['vatRule'], 'vatRate' => $eOperation['vatRate'], 'vatValue' => 0,
			] as $property => $value) {
				$input[$property][] = (string)$value;
			}

		}

		return $this->runPage('doUpdate', 'POST', $input);

	}

	private function eachVat(\Closure $scenario): void {

		foreach([TRUE, FALSE] as $hasVat) {
			$this->createVatYear($hasVat);
			$scenario($hasVat ? 'redevable, ' : 'non redevable, ', $hasVat);
			$this->checkTransaction();
		}

	}

	/** Un exercice de trésorerie dont la TVA se déclare chaque mois. */
	private function createVatYear(bool $hasVat): void {

		$this->createYear($hasVat, \financialYear\FinancialYear::CASH);

		// Les déclarations d'un exercice posé avant celui-ci
		\vat\Declaration::model()
			->whereFrom('LIKE', self::YEAR.'-%')
			->delete();

		// Sans le Lib : le régime se confirme sur l'écran de la TVA, dont le cas ne rejoue pas le formulaire
		\financialYear\FinancialYear::model()
			->whereId($this->eFinancialYear)
			->update(['vatSystem' => \financialYear\FinancialYear::REEL_NORMAL, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/**
	 * Deux exercices de trésorerie qui se suivent, de septembre à août : celui des écritures, et celui d'avant, sans régime de
	 * TVA, qui est rendu. Aucun autre n'est ouvert, pour que la réouverture ne tienne qu'à eux.
	 */
	private function createOffsetYears(): \financialYear\FinancialYear {

		$this->createYear(TRUE, \financialYear\FinancialYear::CASH, (self::YEAR - 1).'-09-01', self::YEAR.'-08-31');
		$eFinancialYearPrevious = $this->eFinancialYear;

		$this->createYear(TRUE, \financialYear\FinancialYear::CASH, self::YEAR.'-09-01', (self::YEAR + 1).'-08-31');

		\financialYear\FinancialYear::model()
			->whereId('NOT IN', [$eFinancialYearPrevious['id'], $this->eFinancialYear['id']])
			->update(['status' => \financialYear\FinancialYear::CLOSE]);

		$this->setYear($this->eFinancialYear, ['vatSystem' => \financialYear\FinancialYear::REEL_NORMAL, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY]);

		return $eFinancialYearPrevious;

	}

	/** Sans le Lib : la clôture, le bilan d'ouverture et le régime ont chacun leur écran, que le cas ne rejoue pas. */
	private function setYear(\financialYear\FinancialYear $eFinancialYear, array $values): void {

		$this->checkTransaction();

		\financialYear\FinancialYear::model()
			->whereId($eFinancialYear)
			->update($values);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/**
	 * Un achat ou une vente et son règlement par la banque, à deux dates de l'année. Une ligne de TVA dépend de la ligne
	 * hors taxe qui la précède, comme une saisie l'écrit, sauf quand le cas la donne sans ce lien : la déclaration ne compte
	 * que les lignes liées. `$payment` porte les colonnes de la ligne de banque.
	 */
	private function createDated(array $lines, string $date, string $paymentDate, array $payment = []): array {

		$first = $this->createGroup($lines, date: self::YEAR.$date);
		$ids = array_keys($this->readRows($first));

		foreach($lines as $position => $line) {

			$isVat = str_starts_with($line[0], '445');

			if($isVat === FALSE) {
				$parent = $ids[$position];
			}

			Operation::model()
				->whereId($ids[$position])
				->update([
					'occurredAt' => $line[2]['occurredAt'] ?? self::YEAR.$date,
					'vatRate' => $line[2]['vatRate'] ?? 20.0,
					'vatRule' => array_key_exists('vatRule', $line[2] ?? []) ? $line[2]['vatRule'] : (str_starts_with($line[0], '4457') ? Operation::VAT_STD_COLLECTED : Operation::VAT_STD),
					'operation' => ($isVat and array_key_exists('operation', $line[2] ?? []) === FALSE) ? $parent : NULL,
				]);

		}

		return [$first, $this->createGroup([['512', -1 * array_sum(array_column($lines, 1)), $payment]], date: self::YEAR.$paymentDate)];

	}

	/**
	 * Regroupe avec ce que la question envoie, et compare chaque colonne de chaque ligne à ce qu'elle annonce. Rend le hash
	 * du groupe réuni.
	 */
	private function mergeDated(string $label, string $first, string $payment): string {

		[$rows, $paymentRows] = [$this->readRows($first), $this->readRows($payment)];
		$date = array_first($paymentRows)['date'];
		$paymentDate = array_first($paymentRows)['paymentDate'] ?? $date;
		$balances = $this->getBalances();

		$action = $this->post([$first, $payment], NULL);

		if($this->assertTrue($action instanceof \ReloadAction, $label.'regroupées ('.$this->describe($action).')') === FALSE) {
			throw new \Exception($label.'le regroupement est refusé, '.$this->describe($action));
		}

		$hash = Operation::model()->whereId(array_key_first($rows))->getValue('hash');
		$after = $this->readRows($hash);

		$this->assertEquals(array_keys($rows + $paymentRows), array_keys($after), $label.'les mêmes lignes, sous un seul hash');

		foreach(array_keys($rows) as $id) {
			$this->assertEquals([$date, $date, $paymentDate], [$after[$id]['date'], $after[$id]['occurredAt'], $after[$id]['paymentDate']], $label.'la date et la date de règlement de la banque');
		}

		$this->assertEquals($this->without($rows, self::CHANGED), $this->without(array_intersect_key($after, $rows), self::CHANGED), $label.'aucune autre colonne ne change');
		$this->assertEquals($this->without($paymentRows, ['hash', 'paymentDate', 'updatedAt']), $this->without(array_intersect_key($after, $paymentRows), ['hash', 'paymentDate', 'updatedAt']), $label.'le règlement garde sa date');
		$this->assertEquals($balances, $this->getBalances(), $label.'le solde de chaque compte ne change pas');

		return $hash;

	}

	/** Le texte de la question. */
	private function readPanel(array $hashes): string {
		return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('</p>', ' ', $this->openQuestion($hashes)))));
	}

	/** Le message de la question refusée. */
	private function readRefusal(array $hashes): string {

		$action = $this->runPage('merge', 'GET', ['hashes' => $hashes], 'journal/operations');

		return ($action instanceof \FailAction) ? implode(' ', array_column($action->getFailWatch()->format(), 1)) : get_class($action);

	}

	/** Les liens du message, à partir de l'exercice auquel ils mènent. */
	private function readRefusalLinks(array $hashes): array {

		preg_match_all('/<a href="[^"]*?(\/exercice\/[^"]*)"/', $this->readRefusal($hashes), $matches);

		return $matches[1];

	}

	/** Les cases que la comptabilité donne à la déclaration du mois. */
	private function getMonth(string $month): string {

		return json_encode(\vat\VatLib::getForCheck($this->eStructure, new \Search([
			'minDate' => self::YEAR.'-'.$month.'-01',
			'maxDate' => date('Y-m-t', strtotime(self::YEAR.'-'.$month.'-01')),
			'financialYear' => $this->eFinancialYear,
		])), JSON_THROW_ON_ERROR);

	}

	/** Une case de la CA3 de mars, puis de celle d'avril, à l'euro comme l'écran la montre. */
	private function getDeclared(string $box): array {

		$eFinancialYear = \financialYear\FinancialYearLib::getById($this->eFinancialYear['id']);

		$this->assertEquals(\vat\Declaration::CA3, \vat\DeclarationLib::getCerfa($eFinancialYear), 'témoin : l\'exercice se déclare sur la CA3');

		return array_map(
			fn(array $period) => (float)\vat\VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYear, \vat\VatLib::getSearchForPeriod(...$period))[$box],
			[[self::YEAR.'-03-01', self::YEAR.'-03-31'], [self::YEAR.'-04-01', self::YEAR.'-04-30']]
		);

	}

	private function createDeclaration(string $month, string $status): \vat\Declaration {

		$this->checkTransaction();

		$from = self::YEAR.'-'.$month.'-01';
		$to = date('Y-m-t', strtotime($from));

		$eDeclaration = new \vat\Declaration([
			'from' => $from,
			'to' => $to,
			'limit' => date('Y-m-19', strtotime($to.' + 1 DAY')),
			'status' => $status,
			'cerfa' => \vat\Declaration::CA3,
			'financialYear' => $this->eFinancialYear,
			'data' => [],
		]);

		// Sans son Lib, qui calculerait ses cases : le cas ne lit que sa période et son statut
		\vat\Declaration::model()->insert($eDeclaration);

		return $eDeclaration;

	}

	private function removeGroup(string $hash): void {
		$this->checkTransaction();
		Operation::model()->whereHash($hash)->delete();
	}

}
?>
