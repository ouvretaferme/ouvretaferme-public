<?php
namespace financialYear;

/**
 * La micro-entreprise selon la forme juridique, dans les deux tenues. Les valeurs attendues viennent des textes :
 * - sont exclus du micro-BIC « les sociétés ou organismes dont les résultats sont imposés selon le régime des sociétés
 *   de personnes défini à l'article 8, à l'exception des sociétés à responsabilité limitée dont l'associé unique est une
 *   personne physique dirigeant cette société » et « les personnes morales passibles de l'impôt sur les sociétés »
 *   (CGI, art. 50-0, 2, c et d) ;
 * - le micro-BNC n'est ouvert, parmi les membres des sociétés des art. 8 et 8 ter, qu'à l'associé unique d'une SARL qui
 *   la dirige (CGI, art. 103) ;
 * - l'indivision et la société de fait relèvent du régime des sociétés de personnes et n'ont pas le micro-BIC
 *   (BOI-BIC-DECLA-10-10-20 du 2026-08-19, § 80).
 * L'entrepreneur individuel garde donc la micro-entreprise, la SARL aussi pour l'EURL que sa catégorie ne distingue pas,
 * et toute autre forme la perd.
 *
 * Un exercice déjà enregistré en micro-entreprise sous sa forme le garde. L'exercice qui en reprend les choix
 * (`FinancialYearLib::buildFromNeighbour()`) ne le recopie pas, ni le micro-BA ou l'impôt sur le revenu gardés d'une
 * association, et le refus dit de créer l'exercice.
 *
 * Les exercices sont posés en mémoire, rien ne s'écrit en base. Lancement : dev/test package=financialYear
 * file=MicroEntrepriseLegalCategory
 */
class MicroEntrepriseLegalCategoryTest extends \account\AccountingTest {

	/**
	 * Les refus que `build()` lève sur un exercice neuf, pour ces propriétés et ces valeurs. `$eFinancialYearNeighbour`
	 * est le voisin dont il reprend les choix, posé comme `FinancialYearLib::buildFromNeighbour()` le pose.
	 */
	private function failsForNew(string $accountingMode, array $properties, array $input, FinancialYear $eFinancialYearNeighbour = new FinancialYear()): array {

		$eFinancialYear = FinancialYearLib::getNewElementForCreate($eFinancialYearNeighbour);
		$eFinancialYear['accountingMode'] = $accountingMode;

		$fw = new \FailWatch();

		$eFinancialYear->build($properties, $input, new \PropertyList('create'));

		return array_column($fw->get(), 1);

	}

	/**
	 * Les refus que `build()` lève sur un exercice enregistré avec `$stored`, pour la liste et les valeurs envoyées. La
	 * copie d'avant la modification (`eOld`) est posée comme la page la pose.
	 */
	private function failsForStored(string $accountingMode, array $stored, array $properties, array $input): array {

		$eFinancialYear = new FinancialYear($stored + [
			'id' => 1,
			'accountingMode' => $accountingMode,
			'accountingType' => FinancialYear::CASH,
			'plan' => FinancialYear::GENERAL,
			'incomeTax' => NULL,
			'status' => FinancialYear::OPEN,
			'closeDate' => NULL,
			'nOperation' => 0,
		]);
		$eFinancialYear['eOld'] = clone $eFinancialYear;

		$fw = new \FailWatch();

		$eFinancialYear->build($properties, $input, new \PropertyList('update'));

		return array_column($fw->get(), 1);

	}

	/**
	 * Pour chaque refus de `failsForStored()`, son nom et la tenue que lit son message : celle de la copie d'avant
	 * l'envoi (`eOld`) de l'exercice passé en argument.
	 */
	private function failArgumentsForStored(string $accountingMode, array $stored, array $properties, array $input): array {

		$eFinancialYear = new FinancialYear($stored + [
			'id' => 1,
			'accountingMode' => $accountingMode,
			'accountingType' => FinancialYear::CASH,
			'plan' => FinancialYear::GENERAL,
			'incomeTax' => NULL,
			'status' => FinancialYear::OPEN,
			'closeDate' => NULL,
			'nOperation' => 0,
		]);
		$eFinancialYear['eOld'] = clone $eFinancialYear;

		$fw = new \FailWatch();

		$eFinancialYear->build($properties, $input, new \PropertyList('update'));

		return array_map(fn(array $fail) => [$fail[1], $fail[2][0]['eOld']['accountingMode']], $fw->get());

	}

	/** Le refus attendu pour la micro-entreprise d'une forme. */
	private function getExpected(int $legalCategory): array {

		return match($legalCategory) {
			\structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL, \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL => [],
			\structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE => ['FinancialYear::taxSystem.legalCategoryOther'],
			default => ['FinancialYear::taxSystem.legalCategory'],
		};

	}

	public function testNewFinancialYear(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$regime = $accountingMode.' : ';

			// Chaque forme de la liste, le texte décidant de chacune
			$this->assertEquals(12, count(\structure\StructureSetting::CATEGORIES_JURIDIQUES), $regime.'les douze formes de la liste');

			foreach(\structure\StructureSetting::CATEGORIES_JURIDIQUES as $legalCategory) {

				$this->assertEquals($this->getExpected($legalCategory), $this->failsForNew($accountingMode, ['taxSystem', 'legalCategory', 'plan'], [
					'taxSystem' => FinancialYear::MICRO_ENTREPRISE,
					'legalCategory' => $legalCategory,
					'plan' => FinancialYear::GENERAL,
				]), $regime.'micro-entreprise sous la forme '.$legalCategory);

			}

			// Le micro-BA n'est pas la micro-entreprise : la forme ne le juge pas ici
			$this->assertEquals([], $this->failsForNew($accountingMode, ['taxSystem', 'legalCategory', 'plan'], [
				'taxSystem' => FinancialYear::MICRO_BA,
				'legalCategory' => 5710,
				'plan' => FinancialYear::AGRICULTURAL,
			]), $regime.'micro-BA d\'une SAS');

		});

	}

	public function testStoredFinancialYear(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$regime = $accountingMode.' : ';

			$microBa = ['taxSystem' => FinancialYear::MICRO_BA, 'plan' => FinancialYear::AGRICULTURAL];
			$microEntreprise = ['taxSystem' => FinancialYear::MICRO_ENTREPRISE];

			// Sans la forme dans l'envoi, le régime se juge sur la forme enregistrée
			$this->assertEquals(['FinancialYear::taxSystem.legalCategory'], $this->failsForStored($accountingMode, $microBa + ['legalCategory' => 5710], ['taxSystem'], ['taxSystem' => FinancialYear::MICRO_ENTREPRISE]), $regime.'une SAS enregistrée ne passe pas en micro-entreprise');
			$this->assertEquals(['FinancialYear::taxSystem.legalCategoryOther'], $this->failsForStored($accountingMode, $microBa + ['legalCategory' => 9999], ['taxSystem'], ['taxSystem' => FinancialYear::MICRO_ENTREPRISE]), $regime.'la forme « autre » enregistrée ne passe pas en micro-entreprise');
			$this->assertEquals([], $this->failsForStored($accountingMode, $microBa + ['legalCategory' => 1000], ['taxSystem'], ['taxSystem' => FinancialYear::MICRO_ENTREPRISE]), $regime.'l\'entrepreneur individuel enregistré passe en micro-entreprise');

			// L'exercice enregistré en micro-entreprise sous une forme exclue le garde, avec ou sans la forme dans l'envoi
			$this->assertEquals([], $this->failsForStored($accountingMode, $microEntreprise + ['legalCategory' => 5710, 'nOperation' => 1], ['taxSystem'], ['taxSystem' => FinancialYear::MICRO_ENTREPRISE]), $regime.'la micro-entreprise enregistrée d\'une SAS se garde');
			$this->assertEquals([], $this->failsForStored($accountingMode, $microEntreprise + ['legalCategory' => 9999], ['taxSystem', 'legalCategory'], ['taxSystem' => FinancialYear::MICRO_ENTREPRISE, 'legalCategory' => 9999]), $regime.'la micro-entreprise enregistrée de la forme « autre » se garde');

			// La forme envoyée seule (l'API modifie une propriété à la fois) se juge avec le régime enregistré
			$this->assertEquals(['FinancialYear::taxSystem.legalCategory'], $this->failsForStored($accountingMode, $microEntreprise + ['legalCategory' => 1000], ['legalCategory'], ['legalCategory' => 5710]), $regime.'l\'entrepreneur individuel en micro-entreprise ne devient pas une SAS');
			$this->assertEquals([], $this->failsForStored($accountingMode, $microEntreprise + ['legalCategory' => 1000], ['legalCategory'], ['legalCategory' => 5410]), $regime.'l\'entrepreneur individuel en micro-entreprise devient une SARL');
			$this->assertEquals([], $this->failsForStored($accountingMode, $microBa + ['legalCategory' => 1000], ['legalCategory'], ['legalCategory' => 5710]), $regime.'un micro-BA devient une SAS');

			// Le refus passe l'exercice à son message, qui lit la tenue enregistrée, même quand l'envoi la change
			foreach([5710 => 'FinancialYear::taxSystem.legalCategory', 9999 => 'FinancialYear::taxSystem.legalCategoryOther'] as $legalCategory => $fail) {
				$this->assertEquals([[$fail, $accountingMode]], $this->failArgumentsForStored($accountingMode, $microBa + ['legalCategory' => $legalCategory], ['taxSystem'], ['taxSystem' => FinancialYear::MICRO_ENTREPRISE]), $regime.'le refus de la forme '.$legalCategory.' passe l\'exercice et sa tenue');
			}

			if($accountingMode === FinancialYear::CASH_RECEIPTS) {
				$this->assertEquals([['FinancialYear::taxSystem.legalCategory', FinancialYear::CASH_RECEIPTS]], $this->failArgumentsForStored($accountingMode, $microBa + ['legalCategory' => 5710], ['taxSystem', 'accountingMode'], ['taxSystem' => FinancialYear::MICRO_ENTREPRISE, 'accountingMode' => FinancialYear::ACCOUNTING]), $regime.'l\'année au livre des recettes qui passe en comptabilité garde sa tenue enregistrée pour le message');
			}

			// Changer de forme se juge : vers une autre forme exclue, la micro-entreprise ne suit pas
			$this->assertEquals(['FinancialYear::taxSystem.legalCategory'], $this->failsForStored($accountingMode, $microEntreprise + ['legalCategory' => 9999], ['taxSystem', 'legalCategory'], ['taxSystem' => FinancialYear::MICRO_ENTREPRISE, 'legalCategory' => 5500]), $regime.'la forme « autre » qui devient une SA perd la micro-entreprise');
			$this->assertEquals([], $this->failsForStored($accountingMode, $microEntreprise + ['legalCategory' => 9999], ['taxSystem', 'legalCategory'], ['taxSystem' => FinancialYear::MICRO_ENTREPRISE, 'legalCategory' => 1000]), $regime.'la forme « autre » qui devient une entreprise individuelle garde la micro-entreprise');

		});

	}

	/**
	 * L'exercice qui reprend les choix d'un voisin (`FinancialYearLib::buildFromNeighbour()`, que `createUntilDate()`
	 * appelle pendant une saisie) ne recopie ni la micro-entreprise gardée d'une forme exclue, ni le micro-BA ou l'impôt
	 * sur le revenu gardés d'une association : le refus dit de créer l'exercice et d'en choisir le régime.
	 */
	public function testNeighbour(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$regime = $accountingMode.' : ';

			$build = function(array $neighbour) use($accountingMode): array {

				$eFinancialYearNeighbour = new FinancialYear($neighbour + [
					'id' => 1,
					'accountingMode' => $accountingMode,
					'incomeTax' => NULL,
				]);

				return $this->failsForNew($accountingMode, ['taxSystem', 'incomeTax', 'legalCategory', 'plan'], [
					'taxSystem' => $eFinancialYearNeighbour['taxSystem'],
					'incomeTax' => $eFinancialYearNeighbour['incomeTax'],
					'legalCategory' => $eFinancialYearNeighbour['legalCategory'],
					'plan' => $eFinancialYearNeighbour['plan'],
				], $eFinancialYearNeighbour);

			};

			$this->assertEquals(['FinancialYear::taxSystem.neighbour'], $build(['taxSystem' => FinancialYear::MICRO_ENTREPRISE, 'legalCategory' => 5710, 'plan' => FinancialYear::GENERAL]), $regime.'la micro-entreprise gardée d\'une SAS ne se recopie pas');
			$this->assertEquals(['FinancialYear::taxSystem.neighbour'], $build(['taxSystem' => FinancialYear::MICRO_ENTREPRISE, 'legalCategory' => 9999, 'plan' => FinancialYear::GENERAL]), $regime.'la micro-entreprise gardée de la forme « autre » ne se recopie pas');
			$this->assertEquals([], $build(['taxSystem' => FinancialYear::MICRO_ENTREPRISE, 'legalCategory' => 1000, 'plan' => FinancialYear::GENERAL]), $regime.'la micro-entreprise d\'un entrepreneur individuel se recopie');
			$this->assertEquals([], $build(['taxSystem' => FinancialYear::MICRO_ENTREPRISE, 'legalCategory' => 5410, 'plan' => FinancialYear::GENERAL]), $regime.'la micro-entreprise d\'une SARL se recopie');
			$this->assertEquals(['FinancialYear::taxSystem.neighbour'], $build(['taxSystem' => FinancialYear::MICRO_BA, 'legalCategory' => 9999, 'plan' => FinancialYear::ASSOCIATION]), $regime.'le micro-BA gardé d\'une association ne se recopie pas');

			// Le voisin ne vient jamais de l'envoi : posté par le client, il est ignoré et le refus reste celui du formulaire
			$this->assertEquals(['FinancialYear::taxSystem.legalCategory'], $this->failsForNew($accountingMode, ['taxSystem', 'legalCategory', 'plan'], [
				'eFinancialYearNeighbour' => 'x',
				'taxSystem' => FinancialYear::MICRO_ENTREPRISE,
				'legalCategory' => 5710,
				'plan' => FinancialYear::GENERAL,
			]), $regime.'un voisin posté par le client est ignoré');

			// Un livre des recettes ne se tient qu'au micro, et un réel s'y refuse d'abord (`taxSystem.cashReceipts`)
			if($accountingMode === FinancialYear::ACCOUNTING) {
				$this->assertEquals(['FinancialYear::incomeTax.neighbour'], $build(['taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE, 'incomeTax' => FinancialYear::IR, 'legalCategory' => 9999, 'plan' => FinancialYear::ASSOCIATION]), $regime.'l\'impôt sur le revenu gardé d\'une association ne se recopie pas');
			}

		});

	}

	/** Le formulaire de l'exercice qui suit une micro-entreprise gardée ne la coche pas : le régime reste à choisir. */
	public function testProposal(): void {

		$this->eachAccountingMode(function(string $accountingMode) {

			$regime = $accountingMode.' : ';

			foreach([5710 => NULL, 9999 => NULL, 1000 => FinancialYear::MICRO_ENTREPRISE, 5410 => FinancialYear::MICRO_ENTREPRISE] as $legalCategory => $expected) {

				$eFinancialYearNeighbour = new FinancialYear(['id' => 1, 'taxSystem' => FinancialYear::MICRO_ENTREPRISE, 'plan' => FinancialYear::GENERAL, 'accountingMode' => $accountingMode, 'legalCategory' => $legalCategory]);

				$eFinancialYear = new FinancialYear(['startDate' => '2091-01-01', 'endDate' => '2091-12-31', 'taxSystem' => FinancialYear::MICRO_ENTREPRISE, 'incomeTax' => NULL, 'plan' => FinancialYear::GENERAL, 'accountingMode' => $accountingMode, 'legalCategory' => $legalCategory]);
				FinancialYearLib::proposeTaxSystem($this->eStructure, $eFinancialYear, $eFinancialYearNeighbour);

				$this->assertEquals($expected, $eFinancialYear['taxSystem'], $regime.'la micro-entreprise du voisin sous la forme '.$legalCategory);

			}

		});

	}

}
?>
