<?php
namespace taxReturn;

/**
 * Une dotation à la provision de l'article 73 A dans un GAEC ou une EARL dont l'exercice n'a pas de nombre d'associés
 * exploitants : le plafond ne se calcule pas (ProvisionLib::getCowsCeiling()), et une alerte le dit au lieu d'annoncer
 * un dépassement compté pour un seul associé. Aucune phrase ne donne alors le plafond d'un associé pour celui de la
 * société. CGI 73 A, I, troisième et quatrième alinéas : 15 000 € par associé exploitant, quatre au plus, minorés de
 * 20 % en 2026 sans engagement contractuel, soit 12 000 € pour un associé, la dotation que tout nombre permet.
 *
 * Joué par la liasse entière, de la dotation enregistrée jusqu'à la phrase, à la 2139 et à la 2143, sur l'exercice 2026
 * de F5, dans la transaction d'AccountingTest. Les bords des autres années de clôture sont dans Provision, le plafond
 * d'un nombre connu dans CowsAssociates.
 *
 * Lancement : dev/test package=taxReturn file=CowsUnchecked
 */
class CowsUncheckedTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const EARL = 6598;
	const GAEC = \structure\StructureSetting::CATEGORIE_GAEC;

	const CODES = ['cowsReduction', 'cowsCeiling', 'cowsUnchecked'];

	public function setUp(): void {

		parent::setUp();

		// Une saisie porte son auteur, et le CLI n'a personne de connecté
		\user\ConnectionLib::setOnline($this->getAdministrator());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline(new \user\User());

		parent::tearDown();

	}

	/** Une EARL sans nombre, 20 000 € : l'alerte du plafond non comparé prend la place du dépassement, dans les quatre régimes. */
	public function testAlertByRegime(): void {

		foreach([TaxReturnLib::FORM_2139 => NULL, TaxReturnLib::FORM_2143 => '5I'] as $form => $case) {

			$eFinancialYear = $this->getFinancialYear($form, self::EARL, NULL);
			$this->saveCows($form, $eFinancialYear, 20000);

			$this->eachRegime(function(string $accountingMode, bool $hasVat) use($form, $case, $eFinancialYear) {

				$eFinancialYear['accountingMode'] = $accountingMode;
				$label = $form.', '.$accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

				$controls = $this->getControls($form, $eFinancialYear, $hasVat);

				$this->assertEquals(['cowsReduction', 'cowsUnchecked'], array_column($controls, 'code'), $label.' : le plafond n\'est pas comparé, aucun dépassement n\'est annoncé');

				$control = $this->expect($controls, 'cowsUnchecked', $label);
				$this->assertEquals([ControlLib::ALERT, $case, NULL, ['dotation' => 20000]], [$control['level'], $control['case'], $control['amount'], $control['gap']], $label.' : une alerte, sans montant de dépassement');

			});

		}

	}

	/**
	 * Jusqu'à 12 000 €, la dotation respecte le plafond quel que soit le nombre, et rien n'est dit du plafond. Dès 12 001 €,
	 * et entre le plafond minoré et le plafond entier, elle peut le dépasser. Un nombre à 0 est un nombre absent.
	 */
	public function testThreshold(): void {

		foreach([TaxReturnLib::FORM_2139, TaxReturnLib::FORM_2143] as $form) {

			foreach([[self::EARL, NULL], [self::EARL, 0], [self::GAEC, NULL], [self::GAEC, 0]] as [$legalCategory, $associates]) {

				$eFinancialYear = $this->getFinancialYear($form, $legalCategory, $associates);

				foreach([12000 => FALSE, 12001 => TRUE, 13000 => TRUE, 15001 => TRUE] as $dotation => $isUnchecked) {

					$this->saveCows($form, $eFinancialYear, $dotation);

					$this->assertEquals(
						$isUnchecked ? ['cowsReduction', 'cowsUnchecked'] : ['cowsReduction'],
						array_column($this->getControls($form, $eFinancialYear), 'code'),
						$form.', forme '.$legalCategory.', nombre '.var_export($associates, TRUE).', '.$dotation.' €'
					);

				}

			}

		}

	}

	/** Le nombre renseigné, le plafond se compare : 20 000 € dépassent les 12 000 € d'un associé, pas les 36 000 € de trois. */
	public function testNumberFilled(): void {

		foreach([TaxReturnLib::FORM_2139, TaxReturnLib::FORM_2143] as $form) {

			$eFinancialYear = $this->getFinancialYear($form, self::EARL, NULL);
			$this->saveCows($form, $eFinancialYear, 20000);

			$this->assertEquals(['cowsReduction', 'cowsUnchecked'], array_column($this->getControls($form, $eFinancialYear), 'code'), $form.', témoin : sans nombre');

			$controls = $this->getControls($form, $this->getFinancialYear($form, self::EARL, 1));
			$this->assertEquals(['cowsReduction', 'cowsCeiling'], array_column($controls, 'code'), $form.' : un associé, le dépassement');
			$this->assertEquals(8000, $this->expect($controls, 'cowsCeiling', $form)['amount'], $form.' : 8 000 € au-delà de 12 000 €');

			$controls = $this->getControls($form, $this->getFinancialYear($form, self::EARL, 3));
			$this->assertEquals(['cowsReduction'], array_column($controls, 'code'), $form.' : trois associés, sous leur plafond');
			$this->assertEquals(36000, $this->expect($controls, 'cowsReduction', $form)['gap']['reducedCeiling'], $form.' : le plafond de trois associés se dit');

		}

	}

	/**
	 * Le plafond non comparé dit son état à qui consulte, et son geste à qui gère la comptabilité. La minoration dit la
	 * dotation réduite dans la limite du plafond réduit, sans donner les 12 000 € d'un associé pour ceux de la société.
	 */
	public function testText(): void {

		$state = 'La dotation de '.$this->money(20000).' à la provision pour augmentation de la valeur des stocks de vaches laitières et allaitantes n\'est pas comparée à son plafond (article 73 A du code général des impôts). Ce plafond dépend du nombre d\'associés exploitants, qui n\'est pas renseigné sur l\'exercice.';
		$gesture = 'Renseignez ce nombre en modifiant l\'exercice comptable.';

		foreach([TaxReturnLib::FORM_2139 => new ControlUi(), TaxReturnLib::FORM_2143 => new Form2143ControlUi()] as $form => $ui) {

			$eFinancialYear = $this->getFinancialYear($form, self::EARL, NULL);
			$get = fn(array $controls, bool $isWritable) => $ui->get($this->getStructure(), $eFinancialYear, $controls, FALSE, [], $isWritable);

			$this->saveCows($form, $eFinancialYear, 20000);
			$controls = $this->getControls($form, $eFinancialYear);

			$this->assertEquals(TRUE, str_contains($get($controls, TRUE), $state.' '.$gesture), $form.' : l\'état, puis le geste');
			$this->assertEquals([TRUE, FALSE], [str_contains($get($controls, FALSE), $state), str_contains($get($controls, FALSE), $gesture)], $form.' : l\'observateur lit l\'état seul');

			// 20 000 € minorés de 20 % donnent 16 000 €, que le plafond minoré borne ensuite
			foreach([20000 => 16000, 5000 => 4000] as $dotation => $reduced) {

				$this->saveCows($form, $eFinancialYear, $dotation);
				$html = $get($this->getControls($form, $eFinancialYear), TRUE);

				$this->assertEquals(TRUE, str_contains($html, 'pour un exercice clos en 2026 (article 73 A du code général des impôts). Si vous avez saisi '.$this->money($dotation).' sans appliquer cette réduction, la dotation est de '.$this->money($reduced).', dans la limite du plafond réduit. Sans cet engagement, corrigez la dotation si elle n\'a pas encore été réduite.'), $form.', '.$dotation.' € : la dotation réduite, puis le geste');
				$this->assertEquals([FALSE, FALSE, FALSE], [str_contains($html, $this->money(12000)), str_contains($html, $this->money(15000)), str_contains($html, 'dépasse')], $form.', '.$dotation.' € : ni le plafond d\'un associé, ni un dépassement');

			}

		}

	}

	/** L'alerte mène à la ligne de la provision et en nomme l'endroit : l'onglet du 2139-E, ou la case 5I du 2149, dont la ligne porte l'ancre de sa case 5K. */
	public function testLink(): void {

		foreach([
			TaxReturnLib::FORM_2139 => [new ControlUi(), 'href="#tax-return-provisions" data-tab="d"', '2139-E, provisions réglementées'],
			TaxReturnLib::FORM_2143 => [new Form2143ControlUi(), 'href="#tax-return-case-5K" data-tab="p"', '2149, case 5I'],
		] as $form => [$ui, $link, $place]) {

			$eFinancialYear = $this->getFinancialYear($form, self::EARL, NULL);
			$this->saveCows($form, $eFinancialYear, 20000);

			$control = $this->expect($this->getControls($form, $eFinancialYear), 'cowsUnchecked', $form);
			$html = $ui->get($this->getStructure(), $eFinancialYear, [$control], FALSE, [], TRUE);

			$this->assertEquals([TRUE, TRUE], [str_contains($html, $link), str_contains($html, $place)], $form.' : le lien et l\'endroit');

		}

	}

	/**
	 * Une liasse déposée avant cette alerte garde les contrôles de sa photo, et leurs phrases : le plafond d'un associé et
	 * son dépassement. Rien n'y est recalculé, et l'écart absent de la photo ne gêne ni la lecture ni l'affichage.
	 */
	public function testPhotoWithoutGap(): void {

		foreach([TaxReturnLib::FORM_2139 => new ControlUi(), TaxReturnLib::FORM_2143 => new Form2143ControlUi()] as $form => $ui) {

			$eFinancialYear = $this->getFinancialYear($form, self::EARL, 1);
			$this->saveCows($form, $eFinancialYear, 20000);

			// Sans nombre, le calcul d'avant cette alerte comptait un associé : sa photo est celle d'une EARL d'un associé, sans l'écart
			$photo = DepositLib::getPhoto($this->getStructure(), $eFinancialYear, $form);
			$this->assertEquals([], $photo['taxReturnData']['gaps']['cowsUnchecked'], $form.', témoin : l\'écart est dans la photo du jour');
			unset($photo['taxReturnData']['gaps']['cowsUnchecked']);

			$read = DepositLib::getFromPhoto(new Deposit([
				'form' => $form,
				'photo' => ['version' => TaxReturnLib::getPhotoVersion($form)] + DepositLib::encodePhoto($photo, $form),
			]));

			$controls = $this->findCows($read['taxReturnData']['controls']);
			$this->assertEquals(['cowsReduction', 'cowsCeiling'], array_column($controls, 'code'), $form.' : les contrôles du dépôt, et eux seuls');

			$html = $ui->get($this->getStructure(), $eFinancialYear, $controls, FALSE, $read['descriptions'], FALSE);

			$this->assertEquals([TRUE, TRUE, FALSE], [
				str_contains($html, 'La dotation est alors de '.$this->money(12000).' au plus. Si vous avez saisi '.$this->money(20000).' sans appliquer cette réduction, la dotation est de '.$this->money(12000).'.'),
				str_contains($html, 'dépasse le plafond de '.$this->money(15000)),
				str_contains($html, 'n\'est pas comparée à son plafond'),
			], $form.' : ses phrases d\'alors');

		}

	}

	/** L'exercice 2026 de F5 à l'impôt sur le revenu, sous le régime qui fait le formulaire. */
	private function getFinancialYear(string $form, int $legalCategory, ?int $associates): \financialYear\FinancialYear {

		// Une copie, que la tenue posée par eachRegime() ne suit pas d'un formulaire à l'autre
		$eFinancialYear = clone $this->financialYearByYear('2026');
		$eFinancialYear['taxSystem'] = match($form) {
			TaxReturnLib::FORM_2139 => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
			TaxReturnLib::FORM_2143 => \financialYear\FinancialYear::BA_REEL_NORMAL,
		};
		$eFinancialYear['incomeTax'] = \financialYear\FinancialYear::IR;
		$eFinancialYear['legalCategory'] = $legalCategory;
		$eFinancialYear['associates'] = $associates;

		// build() ne s'applique pas à un décor qui pose le régime sans formulaire : getData2143() relit l'exercice en base
		\financialYear\FinancialYear::model()->update($eFinancialYear, $eFinancialYear->extracts(['taxSystem', 'incomeTax', 'legalCategory', 'associates']));

		$this->assertEquals([$form, '2026-12-31'], [TaxReturnLib::getForm($eFinancialYear), $eFinancialYear['endDate']], 'le décor fait la '.$form.' d\'un exercice clos en 2026');

		return $eFinancialYear;

	}

	/** La dotation, saisie comme l'écran l'enregistre : une ligne du 2139-E, ou la case 5I du 2149. */
	private function saveCows(string $form, \financialYear\FinancialYear $eFinancialYear, int $dotation): void {

		$eEntry = new Entry(['financialYear' => $eFinancialYear]);

		if($form === TaxReturnLib::FORM_2139) {
			$eEntry->build(['code', 'key', 'value'], ['code' => ProvisionLib::COWS, 'key' => 'dotation', 'value' => (string)$dotation]);
			EntryLib::saveLine($eEntry, NULL);
		} else {
			$eEntry->build(['code', 'value'], ['code' => '2143-5I', 'value' => (string)$dotation]);
			EntryLib::saveCase($eEntry, NULL);
		}

	}

	/** Les contrôles de la minoration et du plafond, dans l'ordre de l'écran. */
	private function getControls(string $form, \financialYear\FinancialYear $eFinancialYear, bool $hasVat = TRUE): array {

		$eStructure = $this->getStructure();
		$ancillary = TaxReturnLib::getAncillary($eFinancialYear, \overview\ThresholdLib::getArticle75($eStructure, $eFinancialYear));

		$data = match($form) {
			TaxReturnLib::FORM_2139 => TaxReturnLib::getData($eStructure, $eFinancialYear, $hasVat, $ancillary),
			TaxReturnLib::FORM_2143 => TaxReturnLib::getData2143($eStructure, $eFinancialYear, $hasVat, $ancillary),
		};

		return $this->findCows($data['controls']);

	}

	private function findCows(array $controls): array {
		return array_values(array_filter($controls, fn(array $control) => in_array($control['code'], self::CODES, TRUE)));
	}

	private function money(int $amount): string {
		return \util\TextUi::money($amount, precision: 0);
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
	private function expect(array $controls, string $code, string $label): array {

		foreach($controls as $control) {
			if($control['code'] === $code) {
				return $control;
			}
		}

		$this->assertFail($label.' : le contrôle '.$code.' est absent');
		return ['code' => $code, 'level' => NULL, 'case' => NULL, 'amount' => NULL, 'gap' => ['reducedCeiling' => NULL]];

	}

}
?>
