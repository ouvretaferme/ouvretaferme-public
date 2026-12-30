<?php
namespace financialYear;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le compte 108 à la clôture d'un exercice tenu au plan des associations. Il y porte les dotations consomptibles des
 * fondations et des fonds de dotation (ANC 2018-06, art. 320-2), et ce plan n'a pas de compte 101 : le code le prenait
 * pour le compte de l'exploitant, cherchait le 101 pour l'y virer, et l'écran de clôture ne s'ouvrait plus.
 *
 * Le solde du 108 n'est ni viré ni bloquant. Il traverse la simulation, la clôture, la réouverture et la refermeture tel
 * quel, puis passe à-nouveau, et l'écran le donne à vérifier. C'est le plan de l'exercice qui décide, et non la forme
 * juridique : une société ou une entreprise individuelle tenue à ce plan suit la même règle, et aux plans agricole et
 * général l'une et l'autre gardent la leur.
 *
 * Les pages sont jouées sur 2026 de F7, son premier exercice, donc sans bilan d'ouverture à attendre. Son plan reçoit les
 * comptes du plan des associations et perd le 101. Le livre des recettes n'a pas d'écran qui lise le 108 : son cas
 * montre que la page s'ouvre et n'en parle pas.
 *
 * L'ouverture d'une entreprise individuelle tenue à ce plan, qui affecte encore son résultat au 108
 * (`OpeningLib::getResultOperation()`), n'est pas jouée ici.
 *
 * Lancement : dev/test package=financialYear file=ClosingAssociation
 */
class ClosingAssociationTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F7;

	const ONGOING = '2026-06-15 10:00:00';
	const ENDED = '2027-02-01 10:00:00';
	const CLOSED_ON = '2027-01-20';

	const ASSOCIATION = \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE;
	const COMPANY = \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL;
	const INDIVIDUAL = \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL;

	/** Les points qui parlent du 108, que l'exercice soit au plan des associations ou non. */
	const KEYS = ['endowmentAccount', 'membersAccount', 'ownerAccount'];

	const ACCOUNTS = [
		'102' => 'Fonds propres sans droit de reprise',
		'103' => 'Fonds propres avec droit de reprise',
		'108' => 'Dotations consomptibles',
		'1081' => 'Dotations consomptibles',
		'1082' => 'Compte ajouté par la structure',
		'1089' => 'Dotations consomptibles inscrites au compte de résultat',
		'4671' => 'Débiteurs divers',
		'4681' => 'Frais des bénévoles',
		'75412' => 'Abandons de frais par les bénévoles',
	];

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::ENDED);

	}

	public function tearDown(): void {

		parent::tearDown();

		// Le rollback a rendu l'assujettissement du décor, le mémo garderait celui du cas
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** 180,00 au crédit du 108 en deux écritures : l'exercice se simule, se clôt, se rouvre, se referme et passe à-nouveau. */
	public function testYearClosesWithItsBalance(): void {

		$this->eachTenue(function(string $accountingType, bool $hasVat, string $label) {

			$eFinancialYear = $this->stage(FinancialYear::ASSOCIATION, self::ASSOCIATION, $accountingType, $hasVat);

			$this->writeBalance($eFinancialYear, 60.0);
			$this->writeBalance($eFinancialYear, 120.0);

			$lines = [['108', \journal\Operation::CREDIT, 60.0], ['108', \journal\Operation::CREDIT, 120.0]];

			foreach(['simulation' => self::ONGOING, 'exercice terminé' => self::ENDED] as $state => $now) {

				$this->setClock($now);

				$data = $this->readPage('close', $eFinancialYear, $label.', '.$state);

				$this->assertEquals([['endowmentAccount', ClosingLib::STATUS_WATCH, -180.0]], $this->getPoints($data->checks), $label.', '.$state.' : un point à vérifier, au montant du solde');
				$this->assertEquals(0.0, $data->accountsToSettle['membersAccount'], $label.', '.$state.' : rien à virer au capital');

			}

			$this->post('doClose', $eFinancialYear);

			$this->assertEquals(FinancialYear::CLOSE, $this->readStatus($eFinancialYear), $label.' : l\'exercice est clos');
			$this->assertEquals($lines, $this->readLines($eFinancialYear), $label.' : la clôture n\'ajoute rien au 108 ni au 101');

			FinancialYearLib::reopen(FinancialYearLib::getById($eFinancialYear['id']));

			$this->post('doReclose', $eFinancialYear);

			$this->assertEquals(FinancialYear::CLOSE, $this->readStatus($eFinancialYear), $label.' : l\'exercice est refermé');
			$this->assertEquals($lines, $this->readLines($eFinancialYear), $label.' : la refermeture non plus');

			$eFinancialYearNext = $this->financialYearByYear('2027');

			$this->assertEquals([], $this->readLines($eFinancialYearNext), $label.' : rien au 108 de 2027 avant son ouverture');

			FinancialYearLib::openFinancialYear($eFinancialYearNext, []);

			$this->assertEquals([['108', \journal\Operation::CREDIT, 180.0]], $this->readLines($eFinancialYearNext), $label.' : 180,00 au 108 de 2027, à-nouveau');

			$this->restart();

		});

	}

	/** Le livre des recettes n'a pas de grand livre : sa page de clôture s'ouvre, et ne dit rien du 108. */
	public function testCashReceiptsBookIsUnchanged(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$eFinancialYear = $this->stage(FinancialYear::ASSOCIATION, self::ASSOCIATION, FinancialYear::CASH, $hasVat, accountingMode: FinancialYear::CASH_RECEIPTS);
			$this->writeBalance($eFinancialYear, 180.0);

			$data = $this->readPage('close', $eFinancialYear, 'livre des recettes');

			$this->assertEquals([], $this->getPoints($data->checks), 'livre des recettes : aucun point sur le 108');

			$this->restart();

		}

	}

	/** Sans solde au 108, aucune des deux pages n'en parle ; avec un solde, chacune des deux le donne à vérifier. */
	public function testPointNeedsABalance(): void {

		$this->eachTenue(function(string $accountingType, bool $hasVat, string $label) {

			foreach(['close' => NULL, 'reclose' => self::CLOSED_ON] as $page => $closeDate) {

				$eFinancialYear = $this->stage(FinancialYear::ASSOCIATION, self::ASSOCIATION, $accountingType, $hasVat, $closeDate);
				// Le point bloquant sans lequel la page de refermeture ne s'ouvre pas
				$this->writeCashflow();

				$this->assertEquals([], $this->getPoints($this->readPage($page, $eFinancialYear, $label.', '.$page)->checks), $label.', '.$page.' : aucun point sans solde');

				$this->writeBalance($eFinancialYear, 180.0);

				$this->assertEquals([['endowmentAccount', ClosingLib::STATUS_WATCH, -180.0]], $this->getPoints($this->readPage($page, $eFinancialYear, $label.', '.$page)->checks), $label.', '.$page.' : un point avec un solde');

				$this->restart();

			}

		});

	}

	/**
	 * Le plan des associations décide, quelle que soit la forme de la structure. Aux plans agricole et général, la société
	 * garde son solde à répartir, et l'entreprise individuelle le voit viré au 101 par la clôture.
	 */
	public function testPlanDecidesNotTheLegalForm(): void {

		$kept = [['108', \journal\Operation::CREDIT, 180.0]];
		$transferred = [['101', \journal\Operation::CREDIT, 180.0], ...$kept, ['108', \journal\Operation::DEBIT, 180.0]];

		foreach([
			'plan des associations, association' => [FinancialYear::ASSOCIATION, self::ASSOCIATION, ['endowmentAccount'], $kept],
			'plan des associations, société' => [FinancialYear::ASSOCIATION, self::COMPANY, ['endowmentAccount'], $kept],
			'plan des associations, entreprise individuelle' => [FinancialYear::ASSOCIATION, self::INDIVIDUAL, ['endowmentAccount'], $kept],
			'plan agricole, société' => [FinancialYear::AGRICULTURAL, self::COMPANY, ['membersAccount'], $kept],
			'plan agricole, entreprise individuelle' => [FinancialYear::AGRICULTURAL, self::INDIVIDUAL, ['ownerAccount'], $transferred],
			'plan général, société' => [FinancialYear::GENERAL, self::COMPANY, ['membersAccount'], $kept],
			'plan général, entreprise individuelle' => [FinancialYear::GENERAL, self::INDIVIDUAL, ['ownerAccount'], $transferred],
		] as $label => [$plan, $legalCategory, $keys, $lines]) {

			$eFinancialYear = $this->stage($plan, $legalCategory, FinancialYear::ACCRUAL, FALSE);
			$this->writeBalance($eFinancialYear, 180.0);

			$this->assertEquals($keys, array_column($this->getPoints($this->readPage('close', $eFinancialYear, $label)->checks), 0), $label.' : le point de l\'écran de clôture');

			$this->post('doClose', $eFinancialYear);

			$this->assertEquals([FinancialYear::CLOSE, $lines], [$this->readStatus($eFinancialYear), $this->readLines($eFinancialYear)], $label.' : ce que la clôture laisse au 108 et au 101');

			$this->restart();

		}

	}

	/**
	 * Le 1081 et le 1089, où une fondation enregistre sa dotation, ne sont pas à vérifier : le point compte le reste du 108,
	 * pareil à la clôture et à la refermeture, et ouvre son grand livre.
	 */
	public function testEndowmentIsLeftOut(): void {

		$endowment = [['626', '1081', 180.0], ['1089', '626', 60.0]];

		foreach([
			'180,00 au 1081 et 60,00 au 1089' => [$endowment, NULL],
			'180,00 au 1081 seul' => [[['626', '1081', 180.0]], NULL],
			'60,00 au 1089 seul' => [[['1089', '626', 60.0]], NULL],
			'les deux, à côté de 180,00 au 108' => [[...$endowment, ['626', '108', 180.0]], -180.0],
			'les deux, à côté de 50,00 au débit du 108' => [[...$endowment, ['108', '626', 50.0]], 50.0],
			'180,00 au 108 et 40,00 à un autre de ses sous-comptes' => [[['626', '108', 180.0], ['626', '1082', 40.0]], -220.0],
		] as $case => [$entries, $amount]) {

			foreach(['close' => NULL, 'reclose' => self::CLOSED_ON] as $page => $closeDate) {

				$label = $case.', '.$page;

				$eFinancialYear = $this->stage(FinancialYear::ASSOCIATION, self::ASSOCIATION, FinancialYear::ACCRUAL, FALSE, $closeDate);
				$this->writeCashflow();

				foreach($entries as [$debit, $credit, $value]) {
					$this->writeEntry($eFinancialYear, $debit, $credit, $value);
				}

				$checks = $this->readPage($page, $eFinancialYear, $label)->checks;

				if($amount === NULL) {
					$this->assertEquals([], $this->getPoints($checks), $label.' : aucun point');
				} else {
					$this->assertEquals([['endowmentAccount', ClosingLib::STATUS_WATCH, $amount]], $this->getPoints($checks), $label.' : le solde du 108 sans la dotation');
					$this->assertEquals('accountLabel=108', parse_url(array_column($checks, NULL, 'key')['endowmentAccount']['url'], PHP_URL_QUERY), $label.' : le lien ouvre le grand livre du 108');
				}

				$this->restart();

			}

		}

	}

	/** Hors du plan des associations, un sous-compte du 108 reste au compte de l'exploitant, quel que soit son numéro. */
	public function testOwnerAccountKeepsItsSubAccounts(): void {

		foreach(['close' => NULL, 'reclose' => self::CLOSED_ON] as $page => $closeDate) {

			$eFinancialYear = $this->stage(FinancialYear::AGRICULTURAL, self::COMPANY, FinancialYear::ACCRUAL, FALSE, $closeDate);
			$this->writeAccount($eFinancialYear, '1081', 'Compte de l\'exploitant');
			$this->writeCashflow();
			$this->writeEntry($eFinancialYear, '626', '1081', 180.0);

			$this->assertEquals(['membersAccount'], array_column($this->getPoints($this->readPage($page, $eFinancialYear, $page)->checks), 0), $page.' : 180,00 au 1081, à répartir');

			$this->restart();

		}

	}

	/** Une refermeture refuse le 108 non soldé d'une entreprise individuelle, sauf au plan des associations. */
	public function testRecloseFollowsThePlan(): void {

		foreach([
			'plan des associations, association' => [FinancialYear::ASSOCIATION, self::ASSOCIATION, FinancialYear::CLOSE],
			'plan des associations, entreprise individuelle' => [FinancialYear::ASSOCIATION, self::INDIVIDUAL, FinancialYear::CLOSE],
			'plan agricole, société' => [FinancialYear::AGRICULTURAL, self::COMPANY, FinancialYear::CLOSE],
			'plan agricole, entreprise individuelle' => [FinancialYear::AGRICULTURAL, self::INDIVIDUAL, FinancialYear::OPEN],
		] as $label => [$plan, $legalCategory, $status]) {

			$eFinancialYear = $this->stage($plan, $legalCategory, FinancialYear::ACCRUAL, FALSE, self::CLOSED_ON);
			$this->writeBalance($eFinancialYear, 180.0);

			$this->post('doReclose', $eFinancialYear);

			$this->assertEquals([$status, [['108', \journal\Operation::CREDIT, 180.0]]], [$this->readStatus($eFinancialYear), $this->readLines($eFinancialYear)], $label.' : l\'état de l\'exercice, et le 108 que rien ne vire');

			$this->restart();

		}

	}

	/**
	 * Chaque correction que l'écran donne éteint le point, une fois le 108 soldé et pas avant. Le 4681 finit sur ce que
	 * l'association doit au bénévole, au crédit, ou sur ce qu'il a à justifier, au débit.
	 */
	public function testEachEntryTurnsThePointOff(): void {

		$paid = [['626', '108']];
		$repaid = [['108', '512']];

		foreach([
			'frais à rembourser' => [FALSE, $paid, [['108', '4681']], -80.0, -180.0],
			'frais auxquels le bénévole renonce' => [FALSE, $paid, [['108', '4681'], ['4681', '75412']], -80.0, 0.0],
			'apport définitif' => [FALSE, $paid, [['108', '102']], -80.0, 0.0],
			'apport avec droit de reprise' => [FALSE, $paid, [['108', '103']], -80.0, 0.0],
			'remboursement d\'une dépense enregistrée' => [FALSE, [['626', '4681'], ...$repaid], [['4681', '108']], 80.0, 0.0],
			'remboursement d\'une dépense jamais enregistrée' => [FALSE, $repaid, [['626', '108']], 80.0, 0.0],
			'le même, redevable de la TVA' => [TRUE, $repaid, [['4681', '108'], ['626', '4681']], 80.0, 0.0],
			'avance à un bénévole' => [FALSE, $repaid, [['4681', '108']], 80.0, 180.0],
			'somme qu\'un membre doit rendre' => [FALSE, $repaid, [['4671', '108']], 80.0, 0.0],
		] as $case => [$hasVat, $initial, $entries, $remaining, $volunteer]) {

			foreach(['close' => NULL, 'reclose' => self::CLOSED_ON] as $page => $closeDate) {

				$label = $case.', '.$page;

				$eFinancialYear = $this->stage(FinancialYear::ASSOCIATION, self::ASSOCIATION, FinancialYear::CASH, $hasVat, $closeDate);
				$this->writeCashflow();

				foreach($initial as [$debit, $credit]) {
					$this->writeEntry($eFinancialYear, $debit, $credit, 180.0);
				}

				foreach([100 => [['endowmentAccount', ClosingLib::STATUS_WATCH, $remaining]], 80 => []] as $amount => $points) {

					foreach($entries as [$debit, $credit]) {
						$this->writeEntry($eFinancialYear, $debit, $credit, (float)$amount);
					}

					$this->assertEquals($points, $this->getPoints($this->readPage($page, $eFinancialYear, $label)->checks), $label.' : le point après une écriture de '.$amount);

				}

				$this->assertEquals($volunteer, $this->readVolunteerBalance($eFinancialYear), $label.' : le solde du 4681');

				$this->restart();

			}

		}

	}

	/** « J'ai vérifié » s'enregistre pour ce point sur les deux pages, et un solde qui change redemande de le vérifier. */
	public function testVerifiedPoint(): void {

		foreach(['close' => NULL, 'reclose' => self::CLOSED_ON] as $page => $closeDate) {

			$eFinancialYear = $this->stage(FinancialYear::ASSOCIATION, self::ASSOCIATION, FinancialYear::ACCRUAL, TRUE, $closeDate);
			$this->writeCashflow();
			$this->writeBalance($eFinancialYear, 180.0);

			$read = function() use($page, $eFinancialYear): array {
				$check = array_column($this->readPage($page, $eFinancialYear, $page)->checks, NULL, 'key')['endowmentAccount'];
				return [$check['checked'] !== NULL, $check['checkedChanged']];
			};

			$this->assertEquals([FALSE, FALSE], $read(), $page.' : jamais vérifié');

			$this->assertEquals(\ReloadAction::class, $this->post('doToggleCheck', $eFinancialYear, ['checkKey' => 'endowmentAccount', 'verified' => '1'])::class, $page.' : la coche est enregistrée');
			$this->assertEquals([TRUE, FALSE], $read(), $page.' : vérifié');

			$this->writeBalance($eFinancialYear, 40.0);

			$this->assertEquals([TRUE, TRUE], $read(), $page.' : 40,00 de plus, à revoir');

			$this->restart();

		}

	}

	/** Au bilan d'une association, le 108 reste dans les fonds propres, débiteur compris, et le bilan est équilibré. */
	public function testBalanceSheetKeepsItInEquity(): void {

		foreach(['créditeur' => 180.0, 'débiteur' => -50.0] as $label => $amount) {

			$eFinancialYear = $this->stage(FinancialYear::ASSOCIATION, self::ASSOCIATION, FinancialYear::ACCRUAL, FALSE);
			$this->writeBalance($eFinancialYear, $amount);

			[$balanceSheetData, , $results] = \overview\BalanceSheetLib::getData($eFinancialYear, new FinancialYear(), isDetailed: FALSE, type: DocumentLib::CLOSING_PROVISIONAL);

			$found = [];

			foreach($balanceSheetData as $category => $lines) {
				foreach($lines as $line) {
					if(str_starts_with((string)$line['class'], '10')) {
						$found[] = [$category, (string)$line['class'], $line['currentNet']];
					}
				}
			}

			$this->assertEquals([['equity', '108', $amount]], $found, $label.' : la ligne du 108');
			$this->assertEquals($amount * -1, $results['current'], $label.' : le résultat lui fait face');

			$this->restart();

		}

	}

	/**
	 * La carte dit à quoi sert le compte, comment corriger l'écriture, et le bon compte de chaque cas, selon le sens du
	 * solde. Elle ne nomme ni l'exploitant, ni des associés, ni le 455, ni le capital, que ce plan n'a pas.
	 */
	public function testCardSpeaksToAnAssociation(): void {

		foreach([
			'jamais clos' => [NULL, 'close', TRUE],
			'rouvert' => [self::CLOSED_ON, 'reclose', FALSE],
		] as $state => [$closeDate, $page, $isChangeable]) {

			foreach([TRUE, FALSE] as $hasVat) {

				foreach(['créditeur' => 180.0, 'débiteur' => -180.0] as $side => $amount) {

					$label = $state.', '.($hasVat ? 'assujettie' : 'non assujettie').', '.$side;

					$eFinancialYear = $this->stage(FinancialYear::ASSOCIATION, self::ASSOCIATION, FinancialYear::ACCRUAL, $hasVat, $closeDate);
					$this->writeCashflow();
					$this->writeBalance($eFinancialYear, $amount);

					$data = $this->readPage($page, $eFinancialYear, $label);
					$card = $this->renderCard($data->e, array_column($data->checks, NULL, 'key')['endowmentAccount']);

					$this->assertTrue(str_contains($card, 'Vérifier le solde du compte 108'), $label.' : le titre, lu '.$card);
					$this->assertTrue(str_contains($card, 'Le compte 108 a un solde de 180,00 €. Dans le plan comptable des associations, il ne sert qu\'aux dotations des fondations et des fonds de dotation.'), $label.' : à quoi sert le compte, lu '.$card);
					$this->assertEquals($isChangeable, str_contains($card, 'le plus simple est d\'en changer le compte'), $label.' : changer le compte d\'abord, tant que rien n\'est clos');
					$this->assertEquals($isChangeable === FALSE, str_contains($card, 'une écriture ajoutée depuis la réouverture'), $label.' : ce qui peut encore être modifié sur un exercice rouvert');
					$this->assertTrue(str_contains($card, 'qui passe le montant du mauvais compte au bon'), $label.' : la nouvelle écriture sinon');
					$this->assertEquals($hasVat, str_contains($card, 'sans taux de TVA'), $label.' : la TVA, dite à une assujettie seulement');

					$isCredit = ($amount > 0.0);

					foreach([
						'Si votre structure est une fondation ou un fonds de dotation et que ce montant est une dotation, vous n\'avez rien à changer.',
						'Des frais payés par un bénévole, à lui rembourser Le bon compte est le 4681.',
						'Des frais payés par un bénévole, qui a renoncé à leur remboursement Le bon compte est le 4681. Enregistrez ensuite le même montant au débit du 4681 et au crédit du 75412.',
						'Un apport définitif aux fonds propres Le bon compte est le 102.',
						'Un apport à rendre si une condition n\'est plus remplie Le bon compte est le 103.',
					] as $case) {
						$this->assertEquals($isCredit, str_contains($card, $case), $label.' : « '.$case.' », pour un solde créditeur, lu '.$card);
					}

					$volunteer = 'Si ces 180,00 € ont remboursé un bénévole, utilisez le compte 4681, Frais des bénévoles. Si sa dépense n\'a jamais été enregistrée, ';

					foreach([
						$volunteer.'utilisez plutôt le compte de cette dépense.' => ($isCredit === FALSE and $hasVat === FALSE),
						$volunteer.'saisissez-la aussi à partir de son justificatif, au crédit du compte 4681, pour que sa TVA puisse être déduite.' => ($isCredit === FALSE and $hasVat),
						'Si un membre doit rendre cette somme, utilisez le compte 4671, Débiteurs divers.' => $isCredit === FALSE,
					] as $case => $isExpected) {
						$this->assertEquals($isExpected, str_contains($card, $case), $label.' : « '.$case.' », pour un solde débiteur, lu '.$card);
					}

					foreach(['75412', '102', '103'] as $class) {
						$this->assertEquals($isCredit, str_contains($card, $class), $label.' : le '.$class.', pour un solde créditeur');
					}

					foreach(['exploitant', 'associé', 'capital', '455', '101'] as $foreign) {
						$this->assertFalse(str_contains($card, $foreign), $label.' : sans « '.$foreign.' »');
					}

					$this->restart();

				}

			}

		}

	}

	/** Le solde repris de l'exercice précédent, que la carte disait de corriger en changeant le compte de l'à-nouveau. */
	public function testCardOfACarriedBalance(): void {

		$this->eachTenue(function(string $accountingType, bool $hasVat, string $label) {

			$eFinancialYear = $this->stage(FinancialYear::ASSOCIATION, self::ASSOCIATION, $accountingType, $hasVat);
			$this->writeBalance($eFinancialYear, 180.0);

			$this->post('doClose', $eFinancialYear);

			$eFinancialYearNext = $this->financialYearByYear('2027');
			FinancialYearLib::openFinancialYear($eFinancialYearNext, []);

			$cOperation = \journal\Operation::model()
				->select(\journal\Operation::getSelection())
				->whereFinancialYear($eFinancialYearNext)
				->whereAccountLabel('LIKE', '108%')
				->getCollection();

			$this->assertEquals(['retained'], array_values($cOperation->makeArray(fn(\journal\Operation $eOperation) => $eOperation->getWriteRefusal())), $label.' : l\'à-nouveau ne peut pas être modifié');

			$data = $this->readPage('close', $eFinancialYearNext, $label.', 2027');
			$card = $this->renderCard($data->e, array_column($data->checks, NULL, 'key')['endowmentAccount']);

			$this->assertTrue(str_contains($card, 'Le compte 108 a un solde de 180,00 €.'), $label.' : le solde repris est à vérifier en 2027, lu '.$card);
			$this->assertTrue(str_contains($card, 'Tant qu\'une écriture de l\'exercice n\'est pas validée, le plus simple est d\'en changer le compte. Un solde repris de l\'exercice précédent ne peut pas être modifié.'), $label.' : la carte ne dit pas de modifier l\'à-nouveau, lu '.$card);
			$this->assertTrue(str_contains($card, 'qui passe le montant du mauvais compte au bon'), $label.' : elle donne la nouvelle écriture');

			$this->restart();

		});

	}

	/** La comptabilité d'une association, à l'engagement et en trésorerie, redevable de la TVA ou non. */
	private function eachTenue(\Closure $scenario): void {

		foreach([FinancialYear::ACCRUAL, FinancialYear::CASH] as $accountingType) {
			foreach([TRUE, FALSE] as $hasVat) {
				$scenario($accountingType, $hasVat, $accountingType.($hasVat ? ', assujettie' : ', non assujettie'));
			}
		}

	}

	/**
	 * 2026 de F7 au plan et à la forme demandés, 2027 avec lui pour qu'il puisse s'ouvrir à sa suite. Sans build() ni les
	 * gestes du produit : le plan d'un exercice ne se change pas une fois ses comptes créés, et le cas ne veut que
	 * l'état que laissent une création à ce plan, puis une clôture et une réouverture.
	 */
	private function stage(string $plan, int $legalCategory, string $accountingType, bool $hasVat, ?string $closeDate = NULL, string $accountingMode = FinancialYear::ACCOUNTING): FinancialYear {

		$cFinancialYear = new \Collection([$this->financialYearByYear('2026'), $this->financialYearByYear('2027')]);

		foreach($cFinancialYear as $eFinancialYear) {

			$this->applyRegime($eFinancialYear, $accountingMode, $hasVat, $accountingType);

			FinancialYear::model()->update($eFinancialYear, [
				'plan' => $plan,
				'legalCategory' => $legalCategory,
				'taxSystem' => ($plan === FinancialYear::AGRICULTURAL) ? FinancialYear::BA_REEL_SIMPLIFIE : FinancialYear::REEL_SIMPLIFIE_GENERAL,
				'status' => FinancialYear::OPEN,
			]);

			if($plan === FinancialYear::ASSOCIATION) {
				$this->writePlan($eFinancialYear);
			}

			\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);

		}

		FinancialYear::model()->update($cFinancialYear->first(), ['closeDate' => $closeDate]);

		FinancialYearLib::deleteCache($this->eStructure);

		$eFinancialYear = $this->financialYearByYear('2026');

		\structure\Structure::getConnected()['eFinancialYear'] = $eFinancialYear;

		return $eFinancialYear;

	}

	/** Les comptes que lit la clôture, tels que le plan des associations les donne : il n'a pas de compte 101. */
	private function writePlan(FinancialYear $eFinancialYear): void {

		\account\Account::model()
			->whereFinancialYear($eFinancialYear)
			->whereClass('LIKE', '101%')
			->delete();

		foreach(self::ACCOUNTS as $class => $description) {
			$this->writeAccount($eFinancialYear, (string)$class, $description);
		}

	}

	private function writeAccount(FinancialYear $eFinancialYear, string $class, string $description): void {

		\account\Account::model()
			->whereFinancialYear($eFinancialYear)
			->whereClass($class)
			->delete();

		$eAccount = new \account\Account([
			'class' => $class,
			'description' => $description,
			'financialYear' => $eFinancialYear,
			'custom' => FALSE,
			'visible' => TRUE,
			'status' => \account\Account::ACTIVE,
			'createdBy' => $this->getAdministrator(),
		]);

		\account\Account::model()->insert($eAccount);

	}

	/** Un frais payé par un bénévole, passé au 108 : le geste relevé sur l'association du signalement. Négatif, le sens inverse. */
	private function writeBalance(FinancialYear $eFinancialYear, float $amount): void {

		if($amount > 0.0) {
			$this->writeEntry($eFinancialYear, '626', '108', $amount);
		} else {
			$this->writeEntry($eFinancialYear, '108', '626', abs($amount));
		}

	}

	private function writeEntry(FinancialYear $eFinancialYear, string $debit, string $credit, float $amount): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([[$debit, \journal\Operation::DEBIT], [$credit, \journal\Operation::CREDIT]] as [$class, $type]) {

			\journal\OperationLib::createFromValues([
				'vatRule' => NULL,
				'financialYear' => $eFinancialYear['id'],
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => '2026-05-12',
				'description' => 'Forfait téléphonique avancé',
				'amount' => $amount,
				'type' => $type,
				'hash' => $hash,
			]);

		}

	}

	/** Une opération bancaire sans écriture. */
	private function writeCashflow(): void {

		$eBankAccount = new \bank\BankAccount([
			'description' => 'Compte courant',
			'accountNumber' => '512',
			'status' => \bank\BankAccount::ACTIVE,
		]);

		\bank\BankAccount::model()->insert($eBankAccount);

		$eImport = new \bank\Import([
			'filename' => 'octobre.ofx',
			'startDate' => '2026-10-01 00:00:00',
			'endDate' => '2026-10-31 00:00:00',
			'status' => \bank\Import::FULL,
			'account' => $eBankAccount,
		]);

		\bank\Import::model()->insert($eImport);

		$eCashflow = new \bank\Cashflow([
			'import' => $eImport,
			'account' => $eBankAccount,
			'date' => '2026-10-12',
			'type' => \bank\Cashflow::DEBIT,
			'amount' => -84.0,
			'memo' => 'PRLV ASSURANCE',
			'status' => \bank\Cashflow::WAITING,
		]);

		\bank\Cashflow::model()->insert($eCashflow);

	}

	/** La page demandée, qui doit s'afficher, avec ce qu'elle a préparé. */
	private function readPage(string $page, FinancialYear $eFinancialYear, string $label): \stdClass {

		$data = new \stdClass();

		$thrown = $this->replayPage('financialYear/index', $page, 'GET', $this->getAdministrator(), [
			'structure' => (string)self::STRUCTURE,
			'id' => (string)$eFinancialYear['id'],
		], data: $data, rethrow: TRUE);

		$this->assertEquals(\ViewAction::class, $thrown::class, $label.' : la page s\'ouvre');

		return $data;

	}

	private function post(string $action, FinancialYear $eFinancialYear, array $input = []): \Throwable {

		return $this->replayPage('financialYear/index', $action, 'POST', $this->getAdministrator(), $input + [
			'structure' => (string)self::STRUCTURE,
			'id' => (string)$eFinancialYear['id'],
		], rethrow: TRUE);

	}

	/** @return list<array{0: string, 1: string, 2: ?float}> La clé, le statut et le montant de chaque point qui parle du 108 */
	private function getPoints(array $checks): array {

		return array_values(array_map(
			fn(array $check) => [$check['key'], $check['status'], $check['amount'] ?? NULL],
			array_filter($checks, fn(array $check) => in_array($check['key'], self::KEYS, TRUE))
		));

	}

	/** La carte du point telle que l'écran la rend, sans balise. */
	private function renderCard(FinancialYear $eFinancialYear, array $check): string {

		$html = new \ReflectionMethod(FinancialYearUi::class, 'closeCheck')->invoke(new FinancialYearUi(), $this->eStructure, $eFinancialYear, $check);

		return trim(preg_replace('/\s+/u', ' ', str_replace(["\u{00A0}", "\u{202F}"], ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES))));

	}

	private function readStatus(FinancialYear $eFinancialYear): string {

		return FinancialYear::model()
			->select('status')
			->whereId($eFinancialYear)
			->getValue('status');

	}

	/** @return list<array{0: string, 1: string, 2: float}> Chaque écriture au 101 ou au 108, par compte, sens et montant */
	private function readLines(FinancialYear $eFinancialYear): array {

		$cOperation = \journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereFinancialYear($eFinancialYear)
			->or(
				fn() => $this->whereAccountLabel('LIKE', '101%'),
				fn() => $this->whereAccountLabel('LIKE', '108%')
			)
			->getCollection();

		$lines = [];

		foreach($cOperation as $eOperation) {
			$lines[] = [substr($eOperation['accountLabel'], 0, 3), $eOperation['type'], $eOperation['amount']];
		}

		sort($lines);

		return $lines;

	}

	/** Débit moins crédit : positif, le bénévole doit à l'association. */
	private function readVolunteerBalance(FinancialYear $eFinancialYear): float {

		return array_sum(\journal\Operation::model()
			->select(['type', 'amount'])
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel('LIKE', '4681%')
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : $eOperation['amount'] * -1));

	}

	/** Un administrateur en poste de la structure de référence. */
	private function getAdministrator(): \user\User {

		$eMember = \structure\Member::model()
			->select(['user' => \user\User::getSelection()])
			->join(\structure\Role::model(), 'm1.role = m2.id AND m2.admin = 1')
			->where('m1.structure', $this->eStructure['id'])
			->where('m1.status', \structure\Member::IN)
			->sort(['m1.id' => SORT_ASC])
			->get();

		if($eMember->empty()) {
			throw new \Exception('Aucun administrateur en poste sur la structure de référence #'.self::STRUCTURE);
		}

		return $eMember['user'];

	}

	/** Rend la base et les mémoires au décor entre deux scénarios, qui clôturent chacun le même exercice. */
	private function restart(): void {

		$this->tearDown();
		$this->setUp();

	}

}
?>
