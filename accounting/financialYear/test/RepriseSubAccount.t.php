<?php
namespace financialYear;

/**
 * Les comptes du cabinet que l'import fait entrer au plan quand le plan n'en porte qu'un parent
 * (`ImportLib::createSubAccounts()`, appelé par `treatImport()` pour l'écran comme pour la reprise) : deux sous-comptes du FEC sous un même parent restent deux comptes, chacun
 * avec la TVA du parent, et la règle de l'import désigne chacun d'eux. Restent sur leur parent les tiers, la banque
 * et les comptes que le règlement ANC 2022-06 retire du plan, et une reprise rejouée ne recrée rien.
 *
 * L'exercice est posé en 2098, une année que le décor F1 ne porte pas, et la transaction le retire, avec le plan
 * et l'import qu'il reçoit.
 *
 * Lancement : dev/test package=financialYear file=RepriseSubAccount
 */
class RepriseSubAccountTest extends \account\AccountingTest {

	private FinancialYear $eFinancialYear;
	private \user\User $eUser;

	public function setUp(): void {

		parent::setUp();

		// Sans build() ni FinancialYearLib::create() : build() refuserait un exercice ouvert de plus à côté
		// de ceux du décor, et create() tirerait le plan du générique, que le test pose lui-même
		$this->eFinancialYear = new FinancialYear([
			'startDate' => '2098-01-01',
			'endDate' => '2098-12-31',
			'status' => FinancialYear::OPEN,
			'accountingType' => FinancialYear::CASH,
			'taxSystem' => FinancialYear::MICRO_BA,
			'legalCategory' => 1000,
			'accountingMode' => FinancialYear::ACCOUNTING,
			'associates' => 1,
		]);

		FinancialYear::model()->insert($this->eFinancialYear);

		$eMember = \structure\Member::model()
			->select(['user'])
			->join(\structure\Role::model(), 'm1.role = m2.id AND m2.admin = 1')
			->where('m1.structure', $this->eStructure['id'])
			->where('m1.status', \structure\Member::IN)
			->sort(['m1.id' => SORT_ASC])
			->get();

		$this->assertTrue($eMember->notEmpty(), 'un administrateur en poste signe la reprise');

		$this->eUser = $eMember['user'];

		foreach([
			['4551', 'Associés comptes courants', NULL, NULL],
			['108', 'Compte de l\'exploitant', NULL, NULL],
			['44566', 'TVA sur autres biens et services', NULL, NULL],
			['601', 'Achats stockés', '44566', 20.0],
			['606', 'Achats non stockés', '44566', 7.0],
			['77', 'Produits exceptionnels', NULL, NULL],
			['79', 'Transferts de charges', NULL, NULL],
			['401', 'Fournisseurs', NULL, NULL],
			['512', 'Banques', NULL, NULL],
			['531', 'Caisse', NULL, NULL],
		] as [$class, $description, $vatClass, $vatRate]) {

			// Sans build() : le décor pose le plan tel que l'exercice le tient, 7 % compris, que la grille refuse
			$eAccount = new \account\Account([
				'financialYear' => $this->eFinancialYear,
				'class' => $class,
				'description' => $description,
				'visible' => TRUE,
				'custom' => FALSE,
				'vatClass' => $vatClass,
				'vatRate' => $vatRate,
				'status' => \account\Account::ACTIVE,
				'createdBy' => $this->eUser,
			]);

			\account\Account::model()->insert($eAccount);

		}

	}

	private function createImport(array $comptes): Import {

		$rules = ['comptes' => [], 'journaux' => [], 'paiements' => []];

		// Des comptes que read() a trouvés en remontant le plan, sauf un troisième élément qui dit le contraire
		foreach($comptes as $fecAccount => $compte) {
			[$account, $label] = $compte;
			$found = $compte[2] ?? TRUE;
			$rules['comptes'][$fecAccount] = ['account' => $account, 'label' => $label, 'found' => $found];
		}

		$eImport = new Import([
			'financialYear' => $this->eFinancialYear,
			'filename' => '123456789FEC20981231.txt',
			'status' => Import::FEEDBACK_REQUESTED,
			'content' => '',
			'rules' => $rules,
			'warningOpening' => FALSE,
			'warningResume' => FALSE,
			'createdBy' => $this->eUser,
		]);

		// Sans ImportLib::create() : il lirait un fichier, et le test pose directement les règles que read() en tire
		Import::model()->insert($eImport);

		return ImportLib::getById($eImport['id']);

	}

	private function run(Import $eImport): Import {

		ImportLib::createSubAccounts($this->eStructure, $eImport, $this->eFinancialYear, $this->eUser);

		return ImportLib::getById($eImport['id']);

	}

	private function getAccount(string $class): \account\Account {

		return \account\Account::model()
			->select(\account\Account::getSelection())
			->whereFinancialYear($this->eFinancialYear)
			->whereClass($class)
			->get();

	}

	public function testTwoSubAccountsUnderOneParentStayTwo(): void {

		$eImport = $this->run($this->createImport([
			'45511000' => ['4551', 'C/C ASSOCIE A'],
			'45512000' => ['4551', 'C/C ASSOCIE B'],
		]));

		$this->assertEquals('45511', $eImport['rules']['comptes']['45511000']['account'], 'le premier compte courant désigne son propre compte');
		$this->assertEquals('45512', $eImport['rules']['comptes']['45512000']['account'], 'le second compte courant désigne le sien, pas celui du premier');

		$eAccount = $this->getAccount('45511');

		$this->assertTrue($eAccount->notEmpty(), '45511 entre au plan de l\'exercice');
		$this->assertEquals('C/C ASSOCIE A', $eAccount['description'], 'le compte prend le libellé du cabinet');
		$this->assertTrue($eAccount['custom'], 'le compte entre comme un compte de la structure');
		$this->assertTrue($eAccount['createdBy']->is($this->eUser), 'le compte porte l\'auteur de la reprise');
		$this->assertTrue($this->getAccount('45512')->notEmpty(), '45512 entre au plan de l\'exercice');

	}

	public function testSummaryNamesSubAccountsWithoutWriting(): void {

		$eImport = $this->createImport([
			'45511000' => ['4551', 'C/C ASSOCIE A'],
			'45512000' => ['4551', 'C/C ASSOCIE B'],
		]);
		$eImport['eFinancialYearTarget'] = $this->eFinancialYear;

		$this->assertEquals(['45511000', '45512000'], ImportLib::getLotSubAccounts(new \Collection([$eImport['id'] => $eImport])), 'le récapitulatif nomme les deux comptes que l\'import créera');
		$this->assertTrue($this->getAccount('45511')->empty(), 'nommer un compte ne l\'écrit pas au plan');
		$this->assertEquals('4551', ImportLib::getById($eImport['id'])['rules']['comptes']['45511000']['account'], 'nommer un compte ne change pas la règle');

		// Un exercice que l'import crée prend à sa création le plan de l'exercice voisin, que getTarget() rend
		$eImport['eFinancialYearTarget'] = new FinancialYear(['startDate' => '2099-01-01', 'endDate' => '2099-12-31']);
		$eImport['eFinancialYearPlan'] = $this->eFinancialYear;

		$this->assertEquals(['45511000', '45512000'], ImportLib::getLotSubAccounts(new \Collection([$eImport['id'] => $eImport])), 'un exercice que l\'import crée nomme les comptes absents du plan voisin');

		$eImport['eFinancialYearPlan'] = new FinancialYear();

		$this->assertEquals([], ImportLib::getLotSubAccounts(new \Collection([$eImport['id'] => $eImport])), 'sans exercice voisin, aucun plan ne se lit et aucun compte ne se nomme');

		$eImportDone = $this->run($eImport);
		$eImportDone['eFinancialYearTarget'] = $this->eFinancialYear;

		$this->assertEquals([], ImportLib::getLotSubAccounts(new \Collection([$eImportDone['id'] => $eImportDone])), 'un compte déjà au plan ne se nomme plus');

	}

	public function testVatIsCopiedFromTheParent(): void {

		$this->run($this->createImport([
			'60120000' => ['601', 'ACHATS SEMENCES'],
		]));

		$eAccount = $this->getAccount('6012');
		$eAccountParent = $this->getAccount('601');

		$this->assertEquals('44566', $eAccount['vatClass'], 'le compte de TVA du parent se recopie');
		$this->assertEquals(20.0, $eAccount['vatRate'], 'le taux du parent se recopie');
		$this->assertEquals(
			\account\AccountUi::getVatRuleByAccount($eAccountParent, $this->eFinancialYear),
			\account\AccountUi::getVatRuleByAccount($eAccount, $this->eFinancialYear),
			'les lignes du sous-compte gardent la règle de TVA qu\'elles avaient sur le parent'
		);
		$this->assertEquals($eAccountParent['incomeCategory'], $eAccount['incomeCategory'], 'la catégorie de revenu suit le parent');

	}

	/**
	 * Un parent personnalisé dont la TVA ne suit pas les contrôles du compte (posée avant eux) : le sous-compte la
	 * recopie, la structure ne l'ayant pas saisie, et la reprise ne s'arrête pas (Account::isVatClassInherited()).
	 */
	public function testIncoherentVatOfACustomParentIsCopied(): void {

		foreach([
			['44571', 'TVA collectée', NULL, FALSE],
			['628', 'Divers', '44571', TRUE],
			['627', 'Services bancaires', '445', TRUE],
		] as [$class, $description, $vatClass, $custom]) {

			// Sans build() : c'est l'état d'avant les contrôles que le test pose, 6x avec une TVA collectée ou absente du plan
			$eAccount = new \account\Account([
				'financialYear' => $this->eFinancialYear,
				'class' => $class,
				'description' => $description,
				'visible' => TRUE,
				'custom' => $custom,
				'vatClass' => $vatClass,
				'vatRate' => NULL,
				'status' => \account\Account::ACTIVE,
				'createdBy' => $this->eUser,
			]);

			\account\Account::model()->insert($eAccount);

		}

		$eImport = $this->run($this->createImport([
			'62810000' => ['628', 'DIVERS'],
			'62710000' => ['627', 'FRAIS BANCAIRES'],
		]));

		$this->assertEquals('44571', $this->getAccount('6281')['vatClass'], 'une TVA du sens contraire se recopie du parent');
		$this->assertEquals('445', $this->getAccount('6271')['vatClass'], 'une TVA absente du plan se recopie aussi');
		$this->assertEquals('6281', $eImport['rules']['comptes']['62810000']['account'], 'la règle désigne le sous-compte');

	}

	public function testRateOutsideTheGridIsNotCopied(): void {

		$eImport = $this->run($this->createImport([
			'60610000' => ['606', 'PETIT MATERIEL'],
		]));

		$eAccount = $this->getAccount('6061');

		$this->assertTrue($eAccount->notEmpty(), 'un taux du parent hors de la grille n\'arrête pas la reprise');
		$this->assertEquals('44566', $eAccount['vatClass'], 'le compte de TVA se recopie quand même');
		$this->assertEquals(NULL, $eAccount['vatRate'], 'le taux hors grille ne se recopie pas');
		$this->assertEquals('6061', $eImport['rules']['comptes']['60610000']['account'], 'la règle désigne le sous-compte');

	}

	public function testAccountsLeftOnTheirParent(): void {

		$eImport = $this->run($this->createImport([
			'77500000' => ['77', 'PRODUITS CESSIONS'],
			'79100000' => ['79', 'TRANSFERTS CHARGES'],
			'40110000' => ['401', 'FOURNISSEURS DIVERS'],
			'51210000' => ['512', 'BANQUE 1'],
			'53110000' => ['531', 'CAISSE 1'],
		]));

		foreach([
			'77500000' => ['77', '775', 'le 775, que le règlement ANC 2022-06 retire du plan'],
			'79100000' => ['79', '791', 'le 791, que le même règlement retire'],
			'40110000' => ['401', '4011', 'un sous-compte de fournisseur, que step=tiers reprend'],
			'51210000' => ['512', '5121', 'la banque, que step=bank numérote'],
			'53110000' => ['531', '5311', 'la caisse, dont le cahier écrit sur son propre compte'],
		] as $fecAccount => [$parent, $class, $what]) {

			$this->assertEquals($parent, $eImport['rules']['comptes'][$fecAccount]['account'], $what.' reste sur son parent');
			$this->assertTrue($this->getAccount($class)->empty(), $what.' n\'entre pas au plan');

		}

	}

	/**
	 * Le parcours de l'écran : un fichier déposé, ses règles extraites comme read() le fait, la correspondance que
	 * l'utilisateur a pu y changer, puis le traitement par la file sans personne en ligne. Rend le compte de chaque
	 * ligne de 455 ou de 108 écrite, indexé par le compte du cabinet.
	 *
	 * @param array<string, string> $choices le compte choisi sur l'écran de correspondance, par compte du cabinet
	 * @return array<string, string>
	 */
	private function treatScreenImport(array $choices = []): array {

		$header = 'JournalCode|JournalLib|EcritureNum|EcritureDate|CompteNum|CompteLib|CompAuxNum|CompAuxLib|PieceRef|PieceDate|EcritureLib|Debit|Credit';

		$eImport = new Import([
			'financialYear' => $this->eFinancialYear,
			'filename' => '123456789FEC20981231.txt',
			'status' => Import::CREATED,
			'financialYearStatus' => NULL,
			'content' => $header."\n".implode("\n", [
				'OD|Operations diverses|1|20980315|45511000|C/C ASSOCIE A|||1|20980315|zzSubAccountAi apport A|0,00|100,00',
				'OD|Operations diverses|1|20980315|51200000|Banque|||1|20980315|zzSubAccountAi apport A|100,00|0,00',
				'OD|Operations diverses|2|20980316|45512000|C/C ASSOCIE B|||2|20980316|zzSubAccountAi apport B|0,00|40,00',
				'OD|Operations diverses|2|20980316|51200000|Banque|||2|20980316|zzSubAccountAi apport B|40,00|0,00',
			]),
			'rules' => [],
			'warningOpening' => FALSE,
			'warningResume' => FALSE,
			'createdBy' => $this->eUser,
		]);

		$eStructure = \structure\StructureLib::getById(self::STRUCTURE);

		$eImport['rules'] = ImportLib::extractRules($eStructure, $eImport, $this->eFinancialYear);

		$this->assertEquals('4551', $eImport['rules']['comptes']['45511000']['account'], 'read() range 45511000 sur 4551, que le plan porte');
		$this->assertTrue($eImport['rules']['comptes']['45511000']['found'], 'read() dit qu\'il a trouvé 4551 en remontant le plan');

		// Ce que l'écran de correspondance écrit pour un compte que l'utilisateur change (ImportLib::importLot())
		foreach($choices as $fecAccount => $account) {
			$eImport['rules']['comptes'][$fecAccount]['account'] = $account;
			$eImport['rules']['comptes'][$fecAccount]['found'] = FALSE;
		}

		// Sans ImportLib::create() : le fichier se dépose tel quel avec ses règles, comme ImportEntryGroupingTest
		Import::model()->insert($eImport);

		$this->assertTrue(ImportLib::treatImport($eStructure, ImportLib::getById($eImport['id'])), 'le fichier est écrit, sans renvoi à l\'utilisateur');

		return \journal\Operation::model()
			->select(['accountLabel', 'accountNumber'])
			->whereFinancialYear($this->eFinancialYear)
			->whereDescription('LIKE', 'zzSubAccountAi%')
			->whereAccountLabel('NOT LIKE', '512%')
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('accountNumber', 'accountLabel');

	}

	public function testScreenImportWritesLinesOnSubAccounts(): void {

		$this->assertTrue($this->getAccount('45511')->empty(), 'le plan ne porte pas 45511 avant l\'import');

		$this->assertEquals(['45511000' => '45511', '45512000' => '45512'], $this->treatScreenImport(), 'chaque compte courant garde son compte, sans se confondre sur 4551');
		$this->assertTrue($this->getAccount('45511')['createdBy']->is($this->eUser), 'le compte porte l\'auteur de l\'import, la file n\'ayant personne en ligne');

	}

	public function testChoiceOnTheScreenIsKept(): void {

		// Un compte choisi hors de la branche (108 pour 45512000) n'atteint pas l'écriture des lignes : treatImport() le
		// refuse par isFromClass(). Il est éprouvé sur createSubAccounts() seul (testAccountOutsideTheBranchIsNotSubdivided()).
		$this->assertEquals(
			['45511000' => '4551', '45512000' => '45512'],
			$this->treatScreenImport(['45511000' => '4551']),
			'les lignes du compte dont l\'utilisateur a choisi le parent restent sur le parent, les autres vont sur leur compte'
		);
		$this->assertTrue($this->getAccount('45511')->empty(), 'le parent choisi ne fait entrer aucun sous-compte au plan');

	}

	public function testAccountOutsideTheBranchIsNotSubdivided(): void {

		$eImport = $this->run($this->createImport([
			'45512000' => ['108', 'C/C ASSOCIE B'],
		]));

		$this->assertEquals('108', $eImport['rules']['comptes']['45512000']['account'], 'un compte qui ne commence pas le numéro du cabinet n\'en est pas le parent');
		$this->assertTrue($this->getAccount('45512')->empty(), 'rien n\'entre au plan sous un compte qui n\'est pas une subdivision');

	}

	public function testChoiceOfTheParentIsKept(): void {

		$eImport = $this->run($this->createImport([
			'45511000' => ['4551', 'C/C ASSOCIE A', FALSE],
		]));

		$this->assertEquals('4551', $eImport['rules']['comptes']['45511000']['account'], 'le parent choisi reste le compte de la règle');
		$this->assertTrue($this->getAccount('45511')->empty(), 'un parent choisi ne fait entrer aucun sous-compte au plan');

	}

	public function testReplayCreatesNothing(): void {

		$eImport = $this->run($this->createImport([
			'45511000' => ['4551', 'C/C ASSOCIE A'],
		]));

		$eImport = $this->run($eImport);

		$this->assertEquals('45511', $eImport['rules']['comptes']['45511000']['account'], 'la règle désigne toujours le sous-compte');
		$this->assertEquals(1, \account\Account::model()->whereFinancialYear($this->eFinancialYear)->whereClass('45511')->count(), 'une reprise rejouée ne recrée pas le compte');

		$eImport = $this->run($this->createImport([
			'45511000' => ['4551', 'C/C ASSOCIE A'],
		]));

		$this->assertEquals('45511', $eImport['rules']['comptes']['45511000']['account'], 'un second import trouve le compte au plan et le désigne');
		$this->assertEquals(1, \account\Account::model()->whereFinancialYear($this->eFinancialYear)->whereClass('45511')->count(), 'un second import ne recrée pas le compte');

	}

}
?>
