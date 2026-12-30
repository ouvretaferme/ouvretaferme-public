<?php
namespace vat;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Une ligne du taux du 3517-AGR se déclare en base × taux, et la TVA collectée de la comptabilité peut s'en écarter. Ce
 * que l'écran en dit pendant la saisie : le montant de la comptabilité sous la case, le nombre de cases modifiées, et ce
 * que « Rétablir » y remet. Sur la CA3 et le 3517-S, la case est pré-remplie à la TVA collectée.
 *
 * La vente est écrite au journal, dans la transaction annulée de `AccountingTest`, et ses cases, ses écarts et son
 * formulaire sont ceux que la page lit. Ne sont pas joués : l'enregistrement et la page elle-même.
 *
 * Lancement : dev/test package=vat file=CerfaAccounted
 */
class CerfaAccountedTest extends \account\AccountingTest {

	use \util\ScreenNodeFixture;

	private const DATE = '2026-08-26'; // fenêtre isolée : aucune autre écriture ce jour-là

	/** Une vente de 66,67 € à 20 % : base × taux donne 13 € */
	private const BASE = 66.67;

	/** Le montant de la case, celui de la comptabilité écrit dessous, si la case est marquée modifiée, le nombre annoncé */
	private const INTACT = ['13', NULL, FALSE, 0];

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

	public function testInvoicedTaxIsTheAccountedAmount(): void {

		$this->eachVatRegime(function(string $label) {

			$this->writeSale(self::BASE, 33.33);

			$this->assertEquals([
				['13', 33, FALSE, 0],
				['33', NULL, FALSE, 0],
				['40', 33, TRUE, 1],
			], $this->play('return [read(), enter(33), enter(40)];'), $label.' : pré-remplie, au montant de la comptabilité, à un troisième montant');

		});

	}

	public function testRestoringInvoicedTaxTakesTheAccountedAmount(): void {

		$this->eachVatRegime(function(string $label) {

			$this->writeSale(self::BASE, 33.33);

			$restored = ['33', NULL, FALSE, 0];

			$this->assertEquals(
				[$restored, $restored, $restored],
				$this->play('return [restore(), (enter(33), restore()), (enter(40), restore())];'),
				$label.' : depuis la case pré-remplie, depuis le montant de la comptabilité, depuis un troisième'
			);

		});

	}

	public function testTaxBelowTheRateIsDeclaredAtTheRate(): void {

		$this->eachVatRegime(function(string $label) {

			$this->writeSale(self::BASE, 5.0);

			$this->assertEquals([
				['13', 5, FALSE, 0],
				['5', NULL, TRUE, 1],
				['13', 5, FALSE, 0],
				['8', 5, TRUE, 1],
				['13', 5, FALSE, 0],
			], $this->play('return [read(), enter(5), restore(), enter(8), restore()];'), $label.' : l\'abaisser est une correction, que « Rétablir » défait');

		});

	}

	public function testGapUnderTheDisplayedEuroIsNotSaid(): void {

		$this->eachVatRegime(function(string $label) {

			$this->writeSale(self::BASE, 13.2);

			$this->assertEquals([
				self::INTACT,
				['20', 13, TRUE, 1],
				self::INTACT,
			], $this->play('return [read(), enter(20), restore()];'), $label.' : 13,20 € et 13,33 € s\'affichent 13 €');

		});

	}

	/** Un écart de 0,67 € change l'euro affiché, sans que l'avertissement le nomme (`CerfaLib::RATE_TAX_TOLERANCE`). */
	public function testOnlyAGapWarnedAboutIsSaid(): void {

		$this->eachVatRegime(function(string $label) {

			$this->writeSale(self::BASE, 14.0);

			$this->assertEquals([
				self::INTACT,
				['14', 13, TRUE, 1],
				self::INTACT,
			], $this->play('return [read(), enter(14), restore()];'), $label.' : la case se lit comme une autre');

			$this->deleteSale();

			$this->writeSale(self::BASE, 14.34);

			$this->assertEquals(['14', NULL, FALSE, 0], $this->play('return restore();'), $label.' : à 1,01 €, l\'avertissement le nomme et « Rétablir » met la comptabilité');

		});

	}

	/** Des avoirs qui dépassent les ventes : la ligne revient à zéro, sa taxe va en ligne 20, et rien de négatif ne s'y déclare. */
	public function testRestoringExcessCreditNotesNeverTakesANegativeAmount(): void {

		$this->eachVatRegime(function(string $label) {

			$this->writeSale(-self::BASE, -13.33);

			$this->assertEquals([['0', NULL, FALSE, 0], ['0', NULL, FALSE, 0]], $this->play('return [read(), (enter(40), restore())];'), $label.' : sans écart, la case se lit comme une autre');

			$this->deleteSale();

			$this->writeSale(-self::BASE, -3.0);

			$this->assertEquals(['0', -3, FALSE, 0], $this->play('enter(40); return restore();'), $label.' : avec un écart, la ligne revient à zéro');

			$this->deleteSale();

			$this->writeSale(30.0, 6.0);
			$this->writeSale(-50.0, -5.0);

			$this->assertEquals([['0', 1, FALSE, 0], ['0', 1, FALSE, 0]], $this->play('return [read(), (enter(40), restore())];'), $label.' : la comptabilité reste positive, la ligne reportée revient à zéro');

		});

	}

	/** Déposée, une déclaration n'annonce plus de case modifiée, et le livre des recettes la fige. */
	public function testDeclaredFormSaysTheAccountedAmount(): void {

		$this->eachVatRegime(function(string $label, \financialYear\FinancialYear $eFinancialYear) {

			$this->writeSale(self::BASE, 33.33);

			$isClosed = $eFinancialYear->isCashReceipts();

			foreach([[33, NULL], [13, 33], [40, 33]] as [$declared, $accounted]) {
				$this->assertEquals(
					[(string)$declared, $accounted, $isClosed, FALSE],
					$this->play('return [tax.value, read()[1], tax.disabled, form.qs(".vat-cerfa-overrides") !== null];', $declared),
					$label.' : '.$declared.' € déclarés'
				);
			}

		});

	}

	public function testOtherFormsArePrefilledWithTheAccountedAmount(): void {

		$forms = [
			Declaration::CA3 => [\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::QUARTERLY],
			Declaration::CA12 => [\financialYear\FinancialYear::REEL_SIMPLIFIE, \financialYear\FinancialYear::ANNUALLY],
		];

		foreach($forms as $cerfa => [$vatSystem, $vatFrequency]) {

			$this->eachVatRegime(function(string $label) use($cerfa) {

				$this->writeSale(self::BASE, 33.33);

				$intact = ['33', NULL, FALSE, 0];

				$this->assertEquals([
					$intact,
					['13', 33, TRUE, 1],
					$intact,
				], $this->play('return [read(), enter(13), restore()];'), $label.' : '.$cerfa);

				$this->deleteSale();

			}, $vatSystem, $vatFrequency);

		}

	}

	/** `$scenario` sous les deux tenues d'une structure assujettie : une non assujettie n'a pas de déclaration (vat.p.php). */
	private function eachVatRegime(\Closure $scenario, string $vatSystem = \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, string $vatFrequency = \financialYear\FinancialYear::ANNUALLY): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenario, $vatSystem, $vatFrequency) {

			if($hasVat === FALSE) {
				return;
			}

			$eFinancialYear = \financialYear\FinancialYearLib::getAll()->find(fn(\financialYear\FinancialYear $e) => str_starts_with($e['startDate'], '2026'))->first();

			$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);

			$eFinancialYear['vatSystem'] = $vatSystem;
			$eFinancialYear['vatFrequency'] = $vatFrequency;

			$this->eStructure['eFinancialYear'] = $eFinancialYear;

			$scenario($accountingMode, $eFinancialYear);

			$this->deleteSale();

		});

	}

	private function writeSale(float $amount, float $tax): void {

		$values = [
			'financialYear' => $this->eStructure['eFinancialYear']['id'],
			'date' => self::DATE,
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

	/** Écriture de masse hors Lib : la pièce ne sort qu'au rollback de la méthode, et le cas suivant doit repartir sans elle. */
	private function deleteSale(): void {

		\journal\Operation::model()->whereDate(self::DATE)->delete();

	}

	/**
	 * `$scenario` joué sur le formulaire du jour, ou sur celui d'une déclaration déposée à `$declared` €. `read()` rend le
	 * montant de la case de la TVA à 20 %, celui de la comptabilité écrit dessous, si elle est marquée modifiée, et le
	 * nombre de cases modifiées que l'écran annonce. `enter()` la remplit et `restore()` clique sur « Rétablir ».
	 */
	private function play(string $scenario, ?int $declared = NULL): ?array {

		$eFinancialYear = $this->eStructure['eFinancialYear'];
		$search = new \Search(['minDate' => self::DATE, 'maxDate' => self::DATE, 'financialYear' => new \financialYear\FinancialYear()]);

		$data = VatLib::getVatDataDeclaration($this->eStructure, $eFinancialYear, $search, precision: 0);

		if($declared !== NULL) {
			$data = ['0207' => $declared, 'eDeclaration' => new Declaration([
				'from' => self::DATE,
				'to' => self::DATE,
				'limit' => self::DATE,
				'financialYear' => $eFinancialYear,
				'accountedWithOperations' => FALSE,
				'declaredAt' => self::DATE.' 12:00:00',
			])] + $data;
		}

		$class = str_replace('Lib', 'Ui', VatLib::resolveCerfaClass($this->eStructure, $eFinancialYear, $search));

		$html = new $class(0)->getCerfa(
			$this->eStructure,
			$data,
			[
				'from' => self::DATE,
				'to' => self::DATE,
				'limit' => self::DATE,
				'financialYear' => $eFinancialYear,
				'openingDeductibleTax' => 0.0,
				'withdrawals' => ['isIndividual' => FALSE, 'isGaec' => FALSE, 'pieces' => []]
			],
			VatLib::getComputedFields($this->eStructure, $eFinancialYear, $search),
			collectedData: VatLib::getCollectedData($this->eStructure, $eFinancialYear, $search),
			rateTax: VatLib::getRateTaxGaps($this->eStructure, $eFinancialYear, $search, $data),
			isDeclared: $declared !== NULL
		);

		return $this->playScreen(['accounting/vat/static/js/vat-cerfa.js'], ['declaration' => $html], [], '
			open(screens.declaration);
			const form = get(".vat-cerfa-form");
			const tax = get(`[name="0207"]`);
			const read = () => {
				const note = tax.nextElementSibling;
				const notice = form.qs(".vat-cerfa-overrides");
				return [
					tax.value,
					(note !== null && note.classList.contains("vat-cerfa-collected")) ? parseInt(note.textContent.replace("En comptabilité ", "").replace("\u2212", "-")) : null,
					tax.classList.contains("vat-cerfa-overridden"),
					(notice === null || notice.classList.contains("hide")) ? 0 : parseInt(notice.qs(".vat-cerfa-overrides-count").textContent)
				];
			};
			const enter = value => { type(tax, value); return read(); };
			const restore = () => { click(get(`[onclick="VatCerfa.restoreCollected(this)"]`)); return read(); };
			'.$scenario
		);

	}

}
?>
