<?php
namespace taxReturn;

/**
 * Le plafond de la provision de l'article 73 A d'un GAEC ou d'une EARL, multiplié par le nombre d'associés exploitants,
 * quatre au plus (CGI 73 A, I, troisième alinéa ; BOI-BA-BASE-20-30-20-20 § 100). Le nombre est celui que l'exercice
 * porte, comme pour la DEP (DeclarationLib::getDepAssociates()), et non le compte des fiches d'associés : une fiche ne
 * dit pas si l'associé exploite, et une personne morale n'exploite pas.
 *
 * Joué par la liasse entière, `getData()` à la 2139 et `getData2143()` à la 2143, sur l'exercice 2026 de F5, une EARL
 * à la clôture le 31/12/2026 : la minoration de 20 % sans engagement contractuel s'applique au plafond (73 A, I,
 * quatrième alinéa), et c'est le plafond minoré que la dotation dépasse. La forme, le nombre d'associés exploitants et
 * l'impôt se posent en mémoire, les fiches d'associés et la dotation en base, dans la transaction d'AccountingTest.
 * L'exercice sans nombre est dans CowsUnchecked.
 *
 * Lancement : dev/test package=taxReturn file=CowsAssociates
 */
class CowsAssociatesTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	/** La France, parmi les pays de \user\UserSetting::COUNTRY_FRANCE */
	const FRANCE = 75;

	const EARL = 6598;

	/**
	 * Une EARL de deux associés personnes physiques dont un seul exploite : 15 000 €, minorés à 12 000 €, et la dotation
	 * de 20 000 € les dépasse de 8 000 €. Compter les fiches donnerait 30 000 €, minorés à 24 000 €, sans alerte.
	 */
	public function testEarlWithOneOperatingAssociateOfTwo(): void {

		\user\ConnectionLib::setOnline($this->getAdministrator());

		$eFinancialYear = $this->getFinancialYear(self::EARL, 1);
		$eStructure = $this->getStructure();

		$this->createAssociate($eFinancialYear, Associate::NATURAL);
		$this->createAssociate($eFinancialYear, Associate::NATURAL);
		$this->createPiece('6872', '148', 20000.0);
		$this->saveCows($eFinancialYear, 20000);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear, $eStructure) {

			$eFinancialYear['accountingMode'] = $accountingMode;
			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$data = TaxReturnLib::getData($eStructure, $eFinancialYear, $hasVat, $this->getAncillary($eStructure, $eFinancialYear));

			$this->assertEquals(2, $data['cAssociate']->count(), $label.' : les deux fiches sont lues');
			$this->assertEquals(['dotation' => 20000, 'ceiling' => 15000, 'reducedCeiling' => 12000, 'reduction' => 20, 'year' => 2026], $data['gaps']['cowsCeiling'], $label.' : un seul associé exploitant, 15 000 € minorés à 12 000 €');

			$control = $this->expect(ControlLib::get($eFinancialYear, $data), 'cowsCeiling');
			$this->assertEquals([ControlLib::ALERT, 8000], [$control['level'], $control['amount']], $label.' : l\'alerte dit les 8 000 € de trop');

		});

		\user\ConnectionLib::setOnline(new \user\User());

	}

	/**
	 * Une EARL de deux associés exploitants, avec une fiche de personne physique et une de personne morale : 30 000 €,
	 * minorés à 24 000 €, que la dotation de 20 000 € ne dépasse pas. Compter les personnes physiques donnerait 15 000 €.
	 */
	public function testEarlCountsTheExerciseNumberNotTheNaturalPersons(): void {

		\user\ConnectionLib::setOnline($this->getAdministrator());

		$eFinancialYear = $this->getFinancialYear(self::EARL, 2);

		$this->createAssociate($eFinancialYear, Associate::NATURAL);
		$this->createAssociate($eFinancialYear, Associate::LEGAL);
		$this->createPiece('6872', '148', 20000.0);
		$this->saveCows($eFinancialYear, 20000);

		$data = $this->getData($eFinancialYear);

		$this->assertEquals([], $data['gaps']['cowsCeiling'], 'sous le plafond minoré de deux associés exploitants, 24 000 €');
		$this->assertEquals(24000, $data['gaps']['cowsReduction']['reducedCeiling'], 'le plafond de deux associés exploitants, minoré de 20 %');

		\user\ConnectionLib::setOnline(new \user\User());

	}

	/** Un GAEC de trois associés exploitants, une seule fiche saisie : 45 000 €, minorés à 36 000 €, dépassés de 4 000 €. */
	public function testGaecOfThree(): void {

		\user\ConnectionLib::setOnline($this->getAdministrator());

		$eFinancialYear = $this->getFinancialYear(\structure\StructureSetting::CATEGORIE_GAEC, 3);

		$this->createAssociate($eFinancialYear, Associate::NATURAL);
		$this->createPiece('6872', '148', 40000.0);
		$this->saveCows($eFinancialYear, 40000);

		$data = $this->getData($eFinancialYear);

		$this->assertEquals(['dotation' => 40000, 'ceiling' => 45000, 'reducedCeiling' => 36000, 'reduction' => 20, 'year' => 2026], $data['gaps']['cowsCeiling'], 'trois associés exploitants, 45 000 € minorés à 36 000 €');

		\user\ConnectionLib::setOnline(new \user\User());

	}

	/** La 2143 lit le même nombre : une EARL de deux fiches et un associé exploitant, 20 000 € en 5I, dans chaque régime. */
	public function testForm2143(): void {

		\user\ConnectionLib::setOnline($this->getAdministrator());

		$eFinancialYear = $this->getFinancialYear(self::EARL, 1);
		$eFinancialYear['taxSystem'] = \financialYear\FinancialYear::BA_REEL_NORMAL;
		$eStructure = $this->getStructure();

		// build() ne s'applique pas à un décor qui pose le régime sans formulaire : getData2143() relit l'exercice en base
		\financialYear\FinancialYear::model()->update($eFinancialYear, $eFinancialYear->extracts(['taxSystem', 'incomeTax']));

		$this->createAssociate($eFinancialYear, Associate::NATURAL);
		$this->createAssociate($eFinancialYear, Associate::NATURAL);
		$this->createPiece('6872', '148', 20000.0);

		$eEntry = new Entry(['financialYear' => $eFinancialYear]);
		$eEntry->build(['code', 'value'], ['code' => '2143-5I', 'value' => '20000']);
		EntryLib::saveCase($eEntry, NULL);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYear, $eStructure) {

			$eFinancialYear['accountingMode'] = $accountingMode;
			$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$data = TaxReturnLib::getData2143($eStructure, $eFinancialYear, $hasVat, $this->getAncillary($eStructure, $eFinancialYear));

			$this->assertEquals(15000, $data['cowsCeiling'], $label.' : un seul associé exploitant');

			$control = $this->expect(ControlLib::getForm2143($eFinancialYear, $data), 'cowsCeiling');
			$this->assertEquals([ControlLib::ALERT, '5I', 8000], [$control['level'], $control['case'], $control['amount']], $label.' : 8 000 € au-delà du plafond minoré, en 5I');

		});

		\user\ConnectionLib::setOnline(new \user\User());

	}

	/**
	 * CGI 73 A, I, troisième alinéa : la multiplication ne vaut pas pour une EARL qui a opté pour l'impôt sur les
	 * sociétés. Sa liasse est la 2033, sans ligne pour la provision : ni plafond ni alerte. Témoin, la même EARL à l'impôt
	 * sur le revenu.
	 */
	public function testCorporateTax(): void {

		$eFinancialYear = $this->getFinancialYear(self::EARL, 2);
		$eStructure = $this->getStructure();

		$this->assertEquals(TaxReturnLib::FORM_2139, TaxReturnLib::getForm($eFinancialYear), 'témoin : à l\'impôt sur le revenu, la 2139');
		$this->assertEquals(TRUE, array_key_exists('cowsCeiling', $this->getData($eFinancialYear)['gaps']), 'témoin : la 2139 contrôle le plafond');

		$eFinancialYear['incomeTax'] = \financialYear\FinancialYear::IS;

		$this->assertEquals(TaxReturnLib::FORM_2065_2033, TaxReturnLib::getForm($eFinancialYear), 'à l\'impôt sur les sociétés, la 2033');
		$this->assertEquals(FALSE, array_key_exists('cowsCeiling', TaxReturnLib::getData2033($eStructure, $eFinancialYear, TRUE)['gaps']), 'la 2033 ne contrôle pas le plafond');

	}

	private function getFinancialYear(int $legalCategory, ?int $associates): \financialYear\FinancialYear {

		$eFinancialYear = $this->financialYearByYear('2026');
		$eFinancialYear['legalCategory'] = $legalCategory;
		$eFinancialYear['associates'] = $associates;
		$eFinancialYear['incomeTax'] = \financialYear\FinancialYear::IR;

		return $eFinancialYear;

	}

	private function getData(\financialYear\FinancialYear $eFinancialYear): array {

		$eStructure = $this->getStructure();

		return TaxReturnLib::getData($eStructure, $eFinancialYear, TRUE, $this->getAncillary($eStructure, $eFinancialYear));

	}

	private function getAncillary(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear): array {
		return TaxReturnLib::getAncillary($eFinancialYear, \overview\ThresholdLib::getArticle75($eStructure, $eFinancialYear));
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

	private function saveCows(\financialYear\FinancialYear $eFinancialYear, int $dotation): void {

		$eEntry = new Entry(['financialYear' => $eFinancialYear]);
		$eEntry->build(['code', 'key', 'value'], ['code' => ProvisionLib::COWS, 'key' => 'dotation', 'value' => (string)$dotation]);
		EntryLib::saveLine($eEntry, NULL);

	}

	/** La dotation passée en comptabilité, au 148, pour que la ligne saisie ne dépasse pas les comptes (`cows`) */
	private function createPiece(string $debitAccountNumber, string $creditAccountNumber, float $amount): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([[\journal\Operation::DEBIT, $debitAccountNumber], [\journal\Operation::CREDIT, $creditAccountNumber]] as [$type, $accountNumber]) {

			\journal\OperationLib::createFromValues([
				'financialYear' => $this->financialYearByYear('2026')['id'],
				'date' => '2026-12-31',
				'accountNumber' => $accountNumber,
				'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
				'journalCode' => \journal\JournalCodeLib::getByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
				'hash' => $hash,
				'description' => 'Provision pour hausse du stock de vaches',
				'type' => $type,
				'amount' => $amount,
			]);

		}

	}

	private function createAssociate(\financialYear\FinancialYear $eFinancialYear, string $type): void {

		$input = match($type) {
			Associate::NATURAL => [
				'type' => Associate::NATURAL,
				'title' => Associate::MRS,
				'lastName' => 'Recette',
				'usageName' => '',
				'firstNames' => 'Paule',
				'birthDate' => '1980-05-12',
				'birthCity' => 'Aurillac',
				'birthDepartment' => '15',
				'birthCountry' => (string)self::FRANCE,
			],
			Associate::LEGAL => [
				'type' => Associate::LEGAL,
				'legalCategory' => '6598',
				'legalName' => 'GFA des Prés Hauts',
				'siren' => '000000018',
			],
		} + [
			'street1' => 'Le Bourg',
			'street2' => '',
			'postcode' => '15130',
			'city' => 'Ytrac',
			'country' => (string)self::FRANCE,
			'quality' => Associate::PARTNER,
			'capitalShare' => '50',
			'shares' => '500',
			'profitShare' => '50',
			'compensation' => '',
			'interest' => '',
			'youngFarmerAllowance' => '',
		];

		$eAssociate = new Associate(['financialYear' => $eFinancialYear, 'form' => TaxReturnLib::FORM_2139]);

		$fw = new \FailWatch();
		$eAssociate->build(AssociateLib::getPropertiesCreate()($eAssociate), $input, new \PropertyList('create'));
		$this->assertEquals(TRUE, $fw->ok(), 'l\'associé se construit');

		AssociateLib::create($eAssociate);

	}

	/** Le contrôle attendu, ou un échec qui le nomme : sa lecture ne doit pas interrompre le fichier */
	private function expect(array $controls, string $code): array {

		foreach($controls as $control) {
			if($control['code'] === $code) {
				return $control;
			}
		}

		$this->assertFail('le contrôle '.$code.' est absent');
		return ['code' => $code, 'level' => NULL, 'case' => NULL, 'amount' => NULL];

	}

}
