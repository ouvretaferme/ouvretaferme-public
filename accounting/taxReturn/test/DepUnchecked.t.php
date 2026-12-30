<?php
namespace taxReturn;

/**
 * Une DEP dont le plafond annuel ne se calcule pas (DeclarationLib::getDepUncheckedGap()) lève une alerte qui le dit,
 * au lieu d'un silence qui laisserait croire la DEP sous son plafond. Deux causes : l'année de clôture absente de
 * DeclarationLib::DEP_CEILINGS (CGI 73 I-4, les montants sont actualisés chaque année), ou le nombre d'associés
 * exploitants qui manque à l'exercice d'un GAEC ou d'une EARL.
 *
 * Joué par la liasse entière, de la DEP et du bénéfice enregistrés jusqu'à la phrase, à la 2139 et à la 2143, sur
 * l'exercice 2026 de F5, dans la transaction d'AccountingTest. La forme, le nombre d'associés et la date de clôture se
 * posent sur l'exercice. Les bords de l'écart sont dans DepCeiling.
 *
 * L'année absente est 2099, que la table ne portera pas : 2027 y entrera quand ses montants auront paru.
 *
 * Lancement : dev/test package=taxReturn file=DepUnchecked
 */
class DepUncheckedTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const EARL = 6598;

	const YEAR_MISSING = '2099-12-31';

	public function setUp(): void {

		parent::setUp();

		// Une saisie porte son auteur, et le CLI n'a personne de connecté
		\user\ConnectionLib::setOnline($this->getAdministrator());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline(new \user\User());

		parent::tearDown();

	}

	/** L'année absente, à la 2139 : une alerte sur la ligne de la DEP, sans montant, dans les quatre régimes. */
	public function testYearMissing(): void {

		$eFinancialYear = $this->getFinancialYear(TaxReturnLib::FORM_2139, self::EARL, 2, self::YEAR_MISSING);
		$this->saveDep(TaxReturnLib::FORM_2139, $eFinancialYear, 5000);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear) {

			$eFinancialYear['accountingMode'] = $accountingMode;
			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$control = $this->expect($this->getData(TaxReturnLib::FORM_2139, $eFinancialYear, $hasVat)['controls'], $label);

			$this->assertEquals([ControlLib::ALERT, DeclarationLib::DEP, NULL], [$control['level'], $control['case'], $control['amount']], $label.' : une alerte, sur la ligne de la DEP');
			$this->assertEquals(['dep' => 5000, 'year' => 2099, 'isYearMissing' => TRUE], $control['gap'], $label.' : l\'année est en cause');

		});

	}

	/** L'année absente, à la 2143, sur sa propre case. */
	public function testForm2143YearMissing(): void {

		$eFinancialYear = $this->getFinancialYear(TaxReturnLib::FORM_2143, self::EARL, 2, self::YEAR_MISSING);
		$this->saveDep(TaxReturnLib::FORM_2143, $eFinancialYear, 5000);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear) {

			$eFinancialYear['accountingMode'] = $accountingMode;
			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$control = $this->expect($this->getData(TaxReturnLib::FORM_2143, $eFinancialYear, $hasVat)['controls'], $label);

			$this->assertEquals([ControlLib::ALERT, Form2143_2026Lib::DECLARATION_DEP, NULL], [$control['level'], $control['case'], $control['amount']], $label.' : une alerte, sur la case de la DEP');
			$this->assertEquals(['dep' => 5000, 'year' => 2099, 'isYearMissing' => TRUE], $control['gap'], $label.' : l\'année est en cause');

		});

	}

	/**
	 * Une EARL sans nombre d'associés exploitants, une année que la table porte : le nombre est en cause, à chaque
	 * formulaire, dès que la DEP dépasse les 50 959 € d'un seul associé. En dessous, elle respecte le plafond de toute
	 * société, et rien ne s'affiche.
	 */
	public function testAssociatesMissing(): void {

		foreach([TaxReturnLib::FORM_2139, TaxReturnLib::FORM_2143] as $form) {

			$eFinancialYear = $this->getFinancialYear($form, self::EARL, NULL, '2026-12-31');

			$this->saveDep($form, $eFinancialYear, 50960);
			$control = $this->expect($this->getData($form, $eFinancialYear)['controls'], $form);

			$this->assertEquals(['dep' => 50960, 'year' => 2026, 'isYearMissing' => FALSE], $control['gap'], $form.' : un euro au-dessus, le nombre d\'associés est en cause');

			$this->saveDep($form, $eFinancialYear, 50959);

			$this->assertEquals(FALSE, in_array('depUnchecked', array_column($this->getData($form, $eFinancialYear)['controls'], 'code'), TRUE), $form.' : au plafond d\'un seul associé, aucune alerte');

		}

	}

	/** Le plafond se calcule : ni l'une ni l'autre alerte sous le plafond, l'alerte de dépassement seule au-dessus. */
	public function testChecked(): void {

		$codes = ['dep', 'depCeiling', 'depUnchecked'];

		foreach([TaxReturnLib::FORM_2139, TaxReturnLib::FORM_2143] as $form) {

			$eFinancialYear = $this->getFinancialYear($form, self::EARL, 1, '2026-12-31');

			$this->saveDep($form, $eFinancialYear, 5000);
			$this->assertEquals([], array_values(array_intersect($codes, array_column($this->getData($form, $eFinancialYear)['controls'], 'code'))), $form.' : 5 000 €, sous le plafond');

			$this->saveDep($form, $eFinancialYear, 60000);
			$this->assertEquals(['depCeiling'], array_values(array_intersect($codes, array_column($this->getData($form, $eFinancialYear)['controls'], 'code'))), $form.' : 60 000 €, au-dessus du plafond de 50 959 €');

		}

	}

	/**
	 * Chaque cause a sa phrase, à la 2139 comme à la 2143. Qui gère la comptabilité lit le geste après l'état,
	 * l'observateur l'état seul.
	 */
	public function testText(): void {

		// Au-dessus du plafond d'un seul associé, pour que les deux causes lèvent l'alerte
		$dep = \util\TextUi::money(60000, precision: 0);

		$year = 'La déduction pour épargne de précaution ('.$dep.') n\'est pas comparée à son plafond annuel. Les montants applicables à un exercice clos en 2099 ne sont pas enregistrés dans '.\L::getVariable('siteName').'.';
		$yearGesture = 'Vérifiez ce plafond à l\'article 73 du code général des impôts, dans sa version applicable aux exercices clos en 2099.';
		$associates = 'La déduction pour épargne de précaution ('.$dep.') n\'est pas comparée à son plafond annuel. Ce plafond dépend du nombre d\'associés exploitants, qui n\'est pas renseigné sur l\'exercice.';
		$associatesGesture = 'Renseignez ce nombre en modifiant l\'exercice comptable.';

		foreach([TaxReturnLib::FORM_2139 => new ControlUi(), TaxReturnLib::FORM_2143 => new Form2143ControlUi()] as $form => $ui) {

			foreach([[self::YEAR_MISSING, $year, $yearGesture, $associates], ['2026-12-31', $associates, $associatesGesture, $year]] as [$endDate, $state, $gesture, $other]) {

				$eFinancialYear = $this->getFinancialYear($form, self::EARL, NULL, $endDate);
				$this->saveDep($form, $eFinancialYear, 60000);

				$control = $this->expect($this->getData($form, $eFinancialYear)['controls'], $form);
				$get = fn(bool $isWritable) => $ui->get($this->getStructure(), $eFinancialYear, [$control], FALSE, [], $isWritable);

				$this->assertEquals([TRUE, FALSE], [str_contains($get(TRUE), $state.' '.$gesture), str_contains($get(TRUE), $other)], $form.', '.$endDate.' : l\'état de sa cause, puis le geste');
				$this->assertEquals([TRUE, FALSE], [str_contains($get(FALSE), $state), str_contains($get(FALSE), $gesture)], $form.', '.$endDate.' : l\'observateur lit l\'état seul');

			}

		}

	}

	/**
	 * Une liasse déposée avant cette alerte se relit depuis sa photo, dont ni les écarts ni les contrôles ne la portent :
	 * rien de neuf ne s'y ajoute, alors que le calcul du jour la lève.
	 */
	public function testPhotoWithoutGap(): void {

		foreach([TaxReturnLib::FORM_2139 => new ControlUi(), TaxReturnLib::FORM_2143 => new Form2143ControlUi()] as $form => $ui) {

			$eFinancialYear = $this->getFinancialYear($form, self::EARL, 2, self::YEAR_MISSING);
			$this->saveDep($form, $eFinancialYear, 5000);

			$photo = DepositLib::getPhoto($this->getStructure(), $eFinancialYear, $form);

			$this->expect($photo['taxReturnData']['controls'], $form.', témoin : le calcul du jour lève l\'alerte');

			// Le décor retire l'écart et son contrôle, comme une photo d'avant l'alerte
			unset($photo['taxReturnData']['gaps']['depUnchecked']);
			$photo['taxReturnData']['controls'] = array_values(array_filter($photo['taxReturnData']['controls'], fn(array $control) => $control['code'] !== 'depUnchecked'));

			$read = DepositLib::getFromPhoto(new Deposit([
				'form' => $form,
				'photo' => ['version' => TaxReturnLib::FORMS[$form]['photoVersion']] + DepositLib::encodePhoto($photo, $form),
			]));

			$this->assertEquals(array_column($photo['taxReturnData']['controls'], 'code'), array_column($read['taxReturnData']['controls'], 'code'), $form.' : les contrôles du dépôt, et eux seuls');

			$html = $ui->get($this->getStructure(), $eFinancialYear, $read['taxReturnData']['controls'], FALSE, $read['descriptions'], FALSE);

			$this->assertEquals([TRUE, FALSE], [str_contains($html, 'util-deck-row'), str_contains($html, 'n\'est pas comparée à son plafond annuel')], $form.' : la liasse déposée se rend sans la phrase');

		}

	}

	/** L'exercice 2026 de F5 à l'impôt sur le revenu, sous le régime qui fait le formulaire. */
	private function getFinancialYear(string $form, int $legalCategory, ?int $associates, string $endDate): \financialYear\FinancialYear {

		$eFinancialYear = $this->financialYearByYear('2026');
		$eFinancialYear['taxSystem'] = match($form) {
			TaxReturnLib::FORM_2139 => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
			TaxReturnLib::FORM_2143 => \financialYear\FinancialYear::BA_REEL_NORMAL,
		};
		$eFinancialYear['incomeTax'] = \financialYear\FinancialYear::IR;
		$eFinancialYear['legalCategory'] = $legalCategory;
		$eFinancialYear['associates'] = $associates;

		// build() ne s'applique pas à un décor qui pose le régime sans formulaire : getData2143() relit l'exercice en base
		\financialYear\FinancialYear::model()->update($eFinancialYear, $eFinancialYear->extracts(['taxSystem', 'incomeTax', 'legalCategory', 'associates']));

		// La clôture reste en mémoire : en base, elle recouvrirait les exercices suivants de la structure
		$eFinancialYear['endDate'] = $endDate;

		$this->assertEquals($form, TaxReturnLib::getForm($eFinancialYear), 'le décor fait la '.$form);

		return $eFinancialYear;

	}

	/**
	 * Un bénéfice de 200 000 € et une DEP en déduction du résultat fiscal, saisis comme l'écran les enregistre. Le bénéfice
	 * passe la dernière tranche aux deux formulaires, FS se lisant après la DEP et XB avant elle.
	 */
	private function saveDep(string $form, \financialYear\FinancialYear $eFinancialYear, int $dep): void {

		[$codeProfit, $codeLine] = match($form) {
			TaxReturnLib::FORM_2139 => ['FS', ResultLib::DEDUCTIONS],
			TaxReturnLib::FORM_2143 => ['2143-XB', '2143-'.ResultLib::DEDUCTIONS],
		};

		$eEntryProfit = new Entry(['financialYear' => $eFinancialYear]);
		$eEntryProfit->build(['code', 'value'], ['code' => $codeProfit, 'value' => '200000']);
		EntryLib::saveCase($eEntryProfit, NULL);

		$eEntryDep = new Entry(['financialYear' => $eFinancialYear]);
		$eEntryDep->build(['code', 'key', 'value'], ['code' => $codeLine, 'key' => ResultLib::DEP, 'value' => (string)$dep]);
		EntryLib::saveLine($eEntryDep, NULL);

	}

	private function getData(string $form, \financialYear\FinancialYear $eFinancialYear, bool $hasVat = TRUE): array {

		$eStructure = $this->getStructure();
		$ancillary = TaxReturnLib::getAncillary($eFinancialYear, \overview\ThresholdLib::getArticle75($eStructure, $eFinancialYear));

		return match($form) {
			TaxReturnLib::FORM_2139 => TaxReturnLib::getData($eStructure, $eFinancialYear, $hasVat, $ancillary),
			TaxReturnLib::FORM_2143 => TaxReturnLib::getData2143($eStructure, $eFinancialYear, $hasVat, $ancillary),
		};

	}

	/** `getData()` lit l'identité de la structure (dénomination, adresse, SIRET), que l'élément d'AccountingTest ne charge pas */
	private function getStructure(): \structure\Structure {

		return \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

	}

	private function getAdministrator(): \user\User {

		return \structure\Member::model()
			->select(['user'])
			->join(\structure\Role::model(), 'm1.role = m2.id AND m2.admin = 1')
			->where('m1.structure', $this->eStructure['id'])
			->where('m1.status', \structure\Member::IN)
			->sort(['m1.id' => SORT_ASC])
			->get()['user'];

	}

	/** Le contrôle attendu, ou un échec qui le nomme : sa lecture ne doit pas interrompre le fichier */
	private function expect(array $controls, string $label): array {

		foreach($controls as $control) {
			if($control['code'] === 'depUnchecked') {
				return $control;
			}
		}

		$this->assertFail($label.' : le contrôle depUnchecked est absent');
		return ['code' => 'depUnchecked', 'level' => ControlLib::ALERT, 'case' => DeclarationLib::DEP, 'key' => NULL, 'associate' => new Associate(), 'amount' => NULL, 'gap' => ['dep' => 0, 'year' => 0, 'isYearMissing' => FALSE]];

	}

}
?>
