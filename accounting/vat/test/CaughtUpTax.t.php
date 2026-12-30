<?php
namespace vat;

/**
 * La taxe que le bloc des écritures rattrapées dit pour une vente omise est celle que la déclaration prend. La CA3 et le
 * 3517-S déclarent la TVA collectée de la comptabilité. Le 3517-AGR déclare base × taux, et la taxe facturée au-delà quand
 * l'avertissement du formulaire nomme l'excédent de la ligne et que ses avoirs ne la rendent pas négative.
 *
 * Les ventes sont écrites au journal et la déclaration du jour précédent est déposée, dans la transaction annulée de
 * `AccountingTest`. Ne sont pas joués : le dépôt et la page elle-même.
 *
 * Lancement : dev/test package=vat file=CaughtUpTax
 */
class CaughtUpTaxTest extends \account\AccountingTest {

	private const ORIGIN = '2026-08-25'; // la période déposée, où la vente a été omise
	private const PERIOD = '2026-08-26'; // la période déclarée

	private const CERFA = [Ca3_2026Lib::class, Ca12_2025Lib::class, Ca12a_2026Lib::class];

	public function init(): void {

		parent::init();

		// Les déclarations lisent le pays, le régime et l'assujettissement : la structure entière
		$this->eStructure = \structure\Structure::model()->select(\structure\Structure::getSelection())->whereId(static::STRUCTURE)->get();

	}

	public function setUp(): void {

		parent::setUp();

		// Les écritures portent leur auteur, l'utilisateur connecté, que la ligne de commande n'a pas
		\user\ConnectionLib::setOnline(\asset\AssetFixtureTest::getUserByStructure($this->eStructure));

	}

	/**
	 * Chaque cas : les ventes de la période, la vente omise, puis la taxe attendue sur la CA3 et le 3517-S, et sur le
	 * 3517-AGR. La taxe dite est aussi ce que la vente omise ajoute à la case déclarée, sauf au 3517-AGR quand la ligne
	 * mêle un excédent et un manque : la valeur suivante est alors ce qu'elle ajoute. La dernière est la case du 3517-AGR,
	 * 0059 quand la ligne que ses avoirs rendent négative y est reportée.
	 */
	public function testTheTaxIsWhatTheSaleAddsToTheDeclaration(): void {

		$cases = [
			'taxe facturée au-delà du taux' => [[], [35.17, 17.58], 17.58, 17.58],
			'taxe facturée au-delà du taux, à côté d\'une vente juste' => [[100.0, 20.0], [35.17, 17.58], 17.58, 17.58],
			'taxe égale au taux' => [[100.0, 20.0], [50.0, 10.0], 10.0, 10.0],
			'taxe inférieure au taux' => [[100.0, 20.0], [50.0, 5.0], 5.0, 10.0],
			'excédent compensé par une vente de la période' => [[100.0, 9.45], [35.17, 17.58], 17.58, 7.03],
			'taxe inférieure au taux, dans une ligne en excédent' => [[100.0, 31.0], [50.0, 5.0], 5.0, 10.0, 5.0],
			'excédent sous la tolérance' => [[], [50.0, 10.99], 10.99, 10.0],
			'excédent à la tolérance' => [[], [50.0, 11.0], 11.0, 11.0],
			'avoir seul, taxe inférieure au taux' => [[], [-50.0, -5.0], -5.0, -10.0, -10.0, '0059'],
			'avoir seul, taxe supérieure au taux' => [[], [-50.0, -15.0], -15.0, -10.0, -10.0, '0059'],
			'avoir à côté d\'une vente, taxe inférieure au taux' => [[100.0, 20.0], [-50.0, -5.0], -5.0, -5.0],
			'excédent dans une ligne que ses avoirs rendent négative' => [[-100.0, -20.0], [35.17, 17.58], 17.58, 7.03, 7.03, '0059'],
		];

		$this->eachVatRegime(function(\financialYear\FinancialYear $eFinancialYear, string $label) use($cases) {

			foreach($cases as $case => $values) {

				[$period, $caughtUp, $expectedAccounted, $expectedAgricultural] = $values;

				foreach(self::CERFA as $cerfaClass) {

					$this->reset();
					$this->declareOrigin($eFinancialYear, self::ORIGIN);

					if($period !== []) {
						$this->writeSale($eFinancialYear, self::PERIOD, ...$period);
					}

					[$before] = $this->getDeclaredTax($eFinancialYear, $cerfaClass);

					$this->writeSale($eFinancialYear, self::ORIGIN, ...$caughtUp);

					[$after, $excess, $carriedFields] = $this->getDeclaredTax($eFinancialYear, $cerfaClass);

					$rows = VatLib::getCaughtUp($this->eStructure, VatLib::getSearchForPeriod(self::PERIOD, self::PERIOD), $cerfaClass, $excess, $carriedFields)['collected'];
					$expected = ($cerfaClass === Ca12a_2026Lib::class) ? $expectedAgricultural : $expectedAccounted;
					$field = ($cerfaClass === Ca12a_2026Lib::class) ? ($values[5] ?? '0207') : '0207';
					$caseLabel = $label.', '.$cerfaClass.', '.$case;

					$this->assertEquals([[$caughtUp[0], $expected, $field]], array_map(fn(array $row) => [$row['base'], $row['tax'], $row['field']], $rows), $caseLabel.' : la vente omise');
					$this->assertEquals(($cerfaClass === Ca12a_2026Lib::class) ? ($values[4] ?? $expected) : $expected, round($after - $before, 2), $caseLabel.' : ce qu\'elle ajoute à la case');

				}

			}

		});

	}

	/**
	 * Au-delà du plafond de l'exercice précédent, la vente omise se déclare par une rectificative : la ligne de cette
	 * déclaration n'en dit rien, et la taxe facturée au-delà du taux se juge sur la vente seule.
	 */
	public function testARectifiedSaleSaysItsInvoicedTax(): void {

		$this->eachVatRegime(function(\financialYear\FinancialYear $eFinancialYear, string $label) {

			$eFinancialYearPrevious = $this->getPreviousFinancialYear($eFinancialYear);

			foreach(self::CERFA as $cerfaClass) {

				foreach([[6000.0, 6000.0, 6000.0], [4500.0, 4500.0, 5000.0]] as [$tax, $expectedAccounted, $expectedAgricultural]) {

					$this->reset();
					$this->declareOrigin($eFinancialYearPrevious, '2025-12-31');
					$this->writeSale($eFinancialYearPrevious, '2025-12-31', 25000.0, $tax);

					$expected = [[25000.0, ($cerfaClass === Ca12a_2026Lib::class) ? $expectedAgricultural : $expectedAccounted]];
					$read = fn(string $nature) => array_map(
						fn(array $row) => [$row['base'], $row['tax']],
						VatLib::getCaughtUp($this->eStructure, VatLib::getSearchForPeriod('2026-01-01', '2026-01-01'), $cerfaClass)[$nature]
					);
					$caseLabel = $label.', '.$cerfaClass.', '.$tax.' € de TVA';

					$this->assertEquals($expected, $read('rectification'), $caseLabel.' : à déclarer par une rectificative');

					VatLib::markRectified('2026-01-01', '2026-01-01');

					$this->assertEquals($expected, $read('rectified'), $caseLabel.' : déclarée par une rectificative');

				}

			}

		});

	}

	/**
	 * Un avoir déclaré par une rectificative, à côté d'une vente d'une autre période qui fait dépasser le plafond : sa ligne
	 * négative est reportée en base × taux au 3517-AGR, quelle que soit la taxe de l'avoir.
	 */
	public function testARectifiedCreditNoteIsCarriedAtTheRate(): void {

		$this->eachVatRegime(function(\financialYear\FinancialYear $eFinancialYear, string $label) {

			$eFinancialYearPrevious = $this->getPreviousFinancialYear($eFinancialYear);

			foreach(self::CERFA as $cerfaClass) {

				foreach([-5.0, -15.0] as $tax) {

					$this->reset();
					$this->declareOrigin($eFinancialYearPrevious, '2025-12-30');
					$this->declareOrigin($eFinancialYearPrevious, '2025-12-31');
					$this->writeSale($eFinancialYearPrevious, '2025-12-30', 25000.0, 5000.0);
					$this->writeSale($eFinancialYearPrevious, '2025-12-31', -50.0, $tax);

					$expected = [['2025-12-30', 25000.0, 5000.0], ['2025-12-31', -50.0, ($cerfaClass === Ca12a_2026Lib::class) ? -10.0 : $tax]];
					$read = fn(string $nature) => array_map(
						fn(array $row) => [$row['from'], $row['base'], $row['tax']],
						VatLib::getCaughtUp($this->eStructure, VatLib::getSearchForPeriod('2026-01-01', '2026-01-01'), $cerfaClass)[$nature]
					);
					$caseLabel = $label.', '.$cerfaClass.', avoir de '.$tax.' € de TVA';

					$this->assertEquals($expected, $read('rectification'), $caseLabel.' : à déclarer par une rectificative');

					VatLib::markRectified('2026-01-01', '2026-01-01');

					$this->assertEquals($expected, $read('rectified'), $caseLabel.' : déclaré par une rectificative');

				}

			}

		});

	}

	/**
	 * La mention à recopier donne la base, le taux et la TVA de chaque taux (BOI-TVA-DECLA-20-20-20-10, § 240), dans la même
	 * forme que la TVA dépasse le taux ou non. Le point-virgule sépare les taux, chacun ayant déjà son « et ».
	 */
	public function testTheMentionGivesEachRate(): void {

		$this->assertMentions([
			'un taux' => [[[20.0, 35.17, 17.58]], ['35 € HT au taux de 20 % et 18 € de TVA.']],
			'deux taux' => [[[20.0, 35.17, 17.58], [5.5, 100.0, 5.5]], ['35 € HT au taux de 20 % et 18 € de TVA ; 100 € HT au taux de 5,5 % et 6 € de TVA.']],
			'trois taux' => [[[20.0, 35.17, 17.58], [5.5, 100.0, 5.5], [10.0, 50.0, 3.0]], ['35 € HT au taux de 20 % et 18 € de TVA ; 100 € HT au taux de 5,5 % et 6 € de TVA ; 50 € HT au taux de 10 % et 3 € de TVA.']],
		]);

	}

	/** Un taux dont la base et la TVA font 0 € n'est pas cité, celui dont une seule des deux est nulle le reste. */
	public function testTheMentionLeavesOutARateAtZero(): void {

		$this->assertMentions([
			'base et taxe nulles' => [[[5.5, 0.0, 0.0], [20.0, 35.17, 17.58]], ['35 € HT au taux de 20 % et 18 € de TVA.']],
			'base et taxe nulles à l\'euro' => [[[5.5, -0.4, 0.3], [20.0, 35.17, 17.58]], ['35 € HT au taux de 20 % et 18 € de TVA.']],
			'base nulle, taxe non nulle' => [[[5.5, 0.0, 3.0]], ['0 € HT au taux de 5,5 % et 3 € de TVA.']],
			'taxe nulle, base non nulle' => [[[5.5, 4.0, 0.22]], ['4 € HT au taux de 5,5 % et 0 € de TVA.']],
		]);

	}

	/** Une période dont tous les taux sont à 0 € n'est pas citée. */
	public function testTheMentionLeavesOutAPeriodAtZero(): void {

		$this->assertMentions([
			'première période nulle' => [[[5.5, 0.0, 0.0, '2026-08-24'], [20.0, 35.17, 17.58]], ['35 € HT au taux de 20 % et 18 € de TVA.']],
			'deux périodes' => [[[5.5, 100.0, 5.5, '2026-08-24'], [20.0, 35.17, 17.58]], ['100 € HT au taux de 5,5 % et 6 € de TVA.', '35 € HT au taux de 20 % et 18 € de TVA.']],
		]);

	}

	/** Sans période à citer, le cadre à recopier n'est pas affiché. */
	public function testNothingToCopyWhenEveryRateIsAtZero(): void {

		$this->assertMentions(['tout à zéro' => [[[5.5, 0.0, 0.0], [20.0, 0.0, 0.0]], NULL]]);

	}

	/**
	 * Chaque cas : les lignes du tableau (taux, base, taxe, jour d'origine), et la fin attendue de la phrase de chaque période,
	 * ou NULL quand le cadre n'est pas affiché. Le tableau garde toujours toutes ses lignes.
	 */
	private function assertMentions(array $cases): void {

		$this->eachVatRegime(function(\financialYear\FinancialYear $eFinancialYear, string $label) use($cases) {

			$this->eStructure['eFinancialYear'] = $eFinancialYear;

			$data = VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYear, VatLib::getSearchForPeriod(self::PERIOD, self::PERIOD));

			foreach($cases as $case => [$rows, $expected]) {

				$html = new Ca12a_2026Ui(0)->getCerfa(
					$this->eStructure,
					$data,
					[
						'from' => self::PERIOD,
						'to' => self::PERIOD,
						'limit' => self::PERIOD,
						'financialYear' => $eFinancialYear,
						'openingDeductibleTax' => 0.0,
						'withdrawals' => ['isIndividual' => FALSE, 'isGaec' => FALSE, 'pieces' => []],
					],
					caughtUp: ['collected' => array_map(fn(array $row): array => [
						'from' => $row[3] ?? self::ORIGIN,
						'to' => $row[3] ?? self::ORIGIN,
						'vatRate' => $row[0],
						'base' => $row[1],
						'tax' => $row[2],
						'field' => '0207',
					], $rows)]
				);

				$caseLabel = $label.', '.$case;

				$this->assertEquals(count($rows), substr_count($html, 'case 0207'), $caseLabel.' : les lignes du tableau');

				if($expected === NULL) {
					$this->assertFalse(str_contains($html, 'vat-caught-up-mention'), $caseLabel.' : aucun cadre à recopier');
					$this->assertFalse(str_contains($html, 'À recopier dans le cadre de correspondance'), $caseLabel.' : aucune phrase d\'introduction');
					continue;
				}

				preg_match('#<span id="vat-caught-up-mention">(.*?)</span> <(?:a|button) #s', $html, $matches);
				$mention = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($matches[1] ?? '')));
				$amounts = array_map(fn(string $sentence) => preg_replace('/^.*ajoutées à cette déclaration\. /u', '', $sentence), preg_split('/ (?=Recettes omises)/u', $mention));

				$this->assertEquals($expected, $amounts, $caseLabel.' : la mention');

			}

		});

	}

	/** Le scénario en trésorerie et à l'engagement, puis au livre des recettes. Une structure non assujettie ne déclare pas. */
	private function eachVatRegime(\Closure $scenario): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenario) {

			if($hasVat === FALSE) {
				return;
			}

			$accountingTypes = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => [\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH],
				\financialYear\FinancialYear::CASH_RECEIPTS => [\financialYear\FinancialYear::CASH],
			};

			foreach($accountingTypes as $accountingType) {

				$eFinancialYear = $this->findFinancialYearByYear('2026');
				$this->applyRegime($eFinancialYear, $accountingMode, $hasVat, $accountingType);

				$eFinancialYear['vatSystem'] = \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE;
				$eFinancialYear['vatFrequency'] = \financialYear\FinancialYear::ANNUALLY;

				$scenario($eFinancialYear, $accountingMode.' / '.$accountingType);

			}

		});

	}

	/**
	 * La TVA à 20 % que la déclaration finit par porter, les excédents qu'elle prend et ses cases reportées : la case pré-remplie, ou la TVA de la
	 * comptabilité quand l'avertissement demande de déclarer son excédent, moins les avoirs reportés à la ligne des
	 * régularisations. La case ne devient jamais négative, comme au bouton « Rétablir ».
	 *
	 * @param class-string<CerfaLib> $cerfaClass
	 */
	private function getDeclaredTax(\financialYear\FinancialYear $eFinancialYear, string $cerfaClass): array {

		$collected = $cerfaClass::getCollected(VatLib::getContext($this->eStructure, $eFinancialYear, VatLib::getSearchForPeriod(self::PERIOD, self::PERIOD), 2), 2);
		$gaps = $cerfaClass::getRateTaxGaps($collected);

		$tax = (($gaps['0207'] ?? 0.0) > 0) ? max($collected['0207'], $collected['0207-accounted']) : $collected['0207'];

		return [round($tax - $collected['0059-credit-notes'], 2), VatLib::getRateTaxExcess($cerfaClass, $collected), VatLib::getRateTaxCarried($cerfaClass, $collected)];

	}

	/** L'exercice 2025, ouvert, avec la tenue de celui de 2026. Selon la base, il manque ou il est clos. */
	private function getPreviousFinancialYear(\financialYear\FinancialYear $eFinancialYear): \financialYear\FinancialYear {

		if($this->findFinancialYearByYear('2025')->empty()) {

			$eFinancialYearPrevious = new \financialYear\FinancialYear([
				'startDate' => '2025-01-01',
				'endDate' => '2025-12-31',
				'status' => \financialYear\FinancialYear::OPEN,
				'taxSystem' => \financialYear\FinancialYear::MICRO_BA,
				'plan' => \financialYear\FinancialYear::AGRICULTURAL,
				'accountingMode' => $eFinancialYear['accountingMode'],
				'accountingType' => $eFinancialYear['accountingType'],
				'vatSystem' => \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE,
				'vatFrequency' => \financialYear\FinancialYear::ANNUALLY,
				'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL,
			]);

			// Hors Lib : le cas veut seulement un exercice et son plan de comptes. La transaction l'emporte.
			\financialYear\FinancialYear::model()->insert($eFinancialYearPrevious);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);
			\account\AccountLib::duplicateForFinancialYear($eFinancialYearPrevious);

		}

		// Hors réouverture : elle déferait aussi les écritures de clôture, que le cas ne lit pas. La transaction l'emporte.
		\financialYear\FinancialYear::model()
			->whereStartDate('LIKE', '2025%')
			->update(['status' => \financialYear\FinancialYear::OPEN]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eFinancialYearPrevious = $this->findFinancialYearByYear('2025');
		$this->applyRegime($eFinancialYearPrevious, $eFinancialYear['accountingMode'], TRUE, $eFinancialYear['accountingType']);

		return $eFinancialYearPrevious;

	}

	/** Écritures de masse hors Lib : le cas part de journées vides et sans déclaration, que le rollback de la méthode rend intactes. */
	private function reset(): void {

		\journal\Operation::model()->whereDate('IN', [self::ORIGIN, self::PERIOD, '2025-12-30', '2025-12-31', '2026-01-01'])->delete();
		DeclarationHistory::model()->whereId('!=', NULL)->delete();
		Declaration::model()->whereId('!=', NULL)->delete();

	}

	private function declareOrigin(\financialYear\FinancialYear $eFinancialYear, string $date): void {

		$eDeclaration = new Declaration([
			'financialYear' => $eFinancialYear,
			'from' => $date,
			'to' => $date,
			'limit' => $date,
			'cerfa' => Declaration::CA3,
			'cerfaYear' => 2026,
			'data' => ['0010' => 0],
			'status' => Declaration::DECLARED,
			'declaredAt' => $date.' 12:00:00',
		]);

		// Hors DeclarationLib::declare() : le cas ne lit que les dates d'une période déposée. La transaction l'emporte.
		Declaration::model()->insert($eDeclaration);

	}

	private function writeSale(\financialYear\FinancialYear $eFinancialYear, string $date, float $amount, float $tax): void {

		$values = [
			'financialYear' => $eFinancialYear['id'],
			'date' => $date,
			'description' => 'Vente à 20 %',
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'vatRule' => \journal\Operation::VAT_STD,
		];

		$write = fn(string $class, float $credit, float $vatRate, array $more = []) => \journal\OperationLib::createFromValues($values + $more + [
			'accountNumber' => $class,
			'accountLabel' => \account\AccountLabelLib::pad($class),
			'amount' => abs($credit),
			'type' => ($credit > 0) ? \journal\Operation::CREDIT : \journal\Operation::DEBIT,
			'vatRate' => $vatRate,
		]);

		$eOperationSale = $write('7011', $amount, 20.0);

		$write(\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, $tax, 20.0, ['operation' => $eOperationSale['id']]);
		$write('512', -round($amount + $tax, 2), 0.0);

	}

}
?>
