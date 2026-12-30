<?php
namespace financialYear;

/**
 * Un exercice rouvert se referme, il ne se clôture pas une seconde fois. L'écran de clôture l'offrait pourtant : son
 * bouton postait `doClose`, que `acceptClose()` refuse dès qu'une date de clôture existe, et la personne lisait une
 * page d'erreur. L'écran poste maintenant `doReclose`, le livre des recettes mène à sa page de refermeture, et un geste
 * envoyé depuis une page restée ouverte reçoit un message.
 *
 * Les routes sont jouées pour de vrai (`\Page::execute()`) sur 2026 de F7, premier exercice, donc sans bilan
 * d'ouverture à attendre, l'horloge au 1er février 2027. Le contenu de l'écran se lit sur sa vue rendue.
 *
 * Les gestes de l'autoconsommation envoyés sur un exercice clos sont dans `ClosingSelfConsumption`.
 *
 * Lancement : dev/test package=financialYear file=CloseReopened
 */
class CloseReopenedTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F7;

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->setClock('2027-02-01 10:00:00');

		\user\ConnectionLib::setOnline($this->getAdministrator());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

		// Le rollback a rendu l'assujettissement du décor, le mémo garderait celui du cas
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** L'écran d'un exercice rouvert offre la refermeture, et elle seule ; jamais clos, il offre la clôture. */
	public function testScreenOffersReclose(): void {

		$this->eachTenue(function(string $accountingMode, string $taxSystem, string $accountingType, bool $hasVat, string $label) {

			$eFinancialYear = $this->stage($accountingMode, $taxSystem, $accountingType, $hasVat, FinancialYear::OPEN, NULL);

			[$action, $data] = $this->runPage('close', 'GET', ['id' => $eFinancialYear['id']]);

			$this->assertEquals(\ViewAction::class, $action::class, $label.', jamais clos : l\'écran de clôture');
			$this->assertEquals([TRUE, FALSE], $this->getGestures($this->render($data, $accountingMode)), $label.', jamais clos : clôturer, et non refermer');

			$eFinancialYear = $this->stage($accountingMode, $taxSystem, $accountingType, $hasVat, FinancialYear::OPEN, '2027-01-20');

			[$action, $data] = $this->runPage('close', 'GET', ['id' => $eFinancialYear['id']]);

			if($accountingMode === FinancialYear::CASH_RECEIPTS) {

				$this->assertEquals(\RedirectAction::class, $action::class, $label.', rouvert : renvoyé');
				$this->assertTrue(str_contains($this->getUrl($action), '/financialYear/:reclose?') and str_ends_with($this->getUrl($action), 'id='.$eFinancialYear['id']), $label.', rouvert : vers la page de refermeture, lu '.$this->getUrl($action));

				[$action, $data] = $this->runPage('reclose', 'GET', ['id' => $eFinancialYear['id']]);

			}

			$this->assertEquals(\ViewAction::class, $action::class, $label.', rouvert : l\'écran s\'ouvre');
			$this->assertEquals([FALSE, TRUE], $this->getGestures($this->render($data, $accountingMode)), $label.', rouvert : refermer, et non clôturer');

		});

	}

	/** Une refermeture n'écrit rien : l'étape de ce que la clôture écrira ne paraît que sur un exercice jamais clos. */
	public function testScreenAnnouncesNoWriting(): void {

		foreach([[NULL, TRUE], ['2027-01-20', FALSE]] as [$closeDate, $isAnnounced]) {

			$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, TRUE, FinancialYear::OPEN, $closeDate);

			// L'adresse d'un écran resté ouvert porte l'onglet demandé
			[, $data] = $this->runPage('close', 'GET', ['id' => $eFinancialYear['id'], 'tab' => FinancialYearUi::TAB_WRITINGS]);
			$html = $this->render($data, FinancialYear::ACCOUNTING);

			$label = ($closeDate === NULL) ? 'jamais clos' : 'rouvert';

			$this->assertEquals($isAnnounced, str_contains($html, 'data-tab="'.FinancialYearUi::TAB_WRITINGS.'"'), $label.' : l\'étape de ce qui sera écrit');
			$this->assertEquals($isAnnounced ? 0 : 1, preg_match('#class="financial-year-tab" data-tab="'.FinancialYearUi::TAB_CLOSE.'"#', $html), $label.' : l\'onglet ouvert');

		}

	}

	/** `doClose` envoyé après coup : un message par état, et rien ne bouge. */
	public function testCloseIsRefusedByAMessage(): void {

		$this->eachTenue(function(string $accountingMode, string $taxSystem, string $accountingType, bool $hasVat, string $label) {

			foreach([
				'rouvert' => [FinancialYear::OPEN, 'closeReopened'],
				'clos' => [FinancialYear::CLOSE, 'closedConcurrent'],
			] as $state => [$status, $fail]) {

				$eFinancialYear = $this->stage($accountingMode, $taxSystem, $accountingType, $hasVat, $status, '2027-01-20');

				[$action] = $this->runPage('doClose', 'POST', ['id' => $eFinancialYear['id']]);

				$this->assertEquals('financialYear\\FinancialYear::'.$fail, $this->getFail($action), $label.', '.$state.' : le message ('.$action::class.')');
				$this->assertEquals([$status, '2027-01-20'], $this->readState($eFinancialYear), $label.', '.$state.' : l\'exercice ne bouge pas');

			}

		});

	}

	/**
	 * Une page de clôture restée ouverte pendant qu'une écriture rompait la balance, ou qu'une année précédente était
	 * rouverte : un message, et non une page d'erreur, et l'exercice reste ouvert.
	 */
	public function testCloseOfAChangedYearIsRefusedByAMessage(): void {

		$this->eachTenue(function(string $accountingMode, string $taxSystem, string $accountingType, bool $hasVat, string $label) {

			$eFinancialYear = $this->stage($accountingMode, $taxSystem, $accountingType, $hasVat, FinancialYear::OPEN, NULL);

			if($accountingMode === FinancialYear::CASH_RECEIPTS) {
				$this->reopenPreviousYear($eFinancialYear);
			} else {
				$this->writeLine($eFinancialYear, '616', 120.0, \journal\Operation::DEBIT, \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE));
			}

			[$action] = $this->runPage('doClose', 'POST', ['id' => $eFinancialYear['id']]);

			$this->assertEquals('financialYear\\FinancialYear::notClosedChanged', $this->getFail($action), $label.' : le message ('.$action::class.')');
			$this->assertTrue(str_contains((string)$this->getMessage($action), 'a changé depuis l\'affichage de la page'), $label.' : écrit à l\'écran, lu '.$this->getMessage($action));
			$this->assertEquals([FinancialYear::OPEN, ''], $this->readState($eFinancialYear), $label.' : l\'exercice reste ouvert');

			$this->restart();

		});

	}

	/**
	 * Deux envois de `doClose`, puis de `doReclose` : le second reçoit un message, et n'ajoute ni écriture, ni dotation, ni
	 * ligne au journal des événements, ni archive.
	 */
	public function testSecondSendChangesNothing(): void {

		$this->eachTenue(function(string $accountingMode, string $taxSystem, string $accountingType, bool $hasVat, string $label) {

			$eFinancialYear = $this->stage($accountingMode, $taxSystem, $accountingType, $hasVat, FinancialYear::OPEN, NULL);

			foreach([
				'doClose' => ['closedConcurrent', []],
				'doReclose' => ['reclosedConcurrent', ['confirmed' => '1']],
			] as $page => [$fail, $input]) {

				[$action] = $this->runPage($page, 'POST', ['id' => $eFinancialYear['id']] + $input);

				$this->assertEquals([\RedirectAction::class, FinancialYear::CLOSE], [$action::class, $this->readState($eFinancialYear)[0]], $label.', '.$page.' : le premier envoi passe, lu '.$this->getFail($action));

				$written = $this->countWritten($eFinancialYear);

				[$action] = $this->runPage($page, 'POST', ['id' => $eFinancialYear['id']] + $input);

				$this->assertEquals('financialYear\\FinancialYear::'.$fail, $this->getFail($action), $label.', '.$page.' : le second reçoit un message ('.$action::class.')');
				$this->assertEquals($written, $this->countWritten($eFinancialYear), $label.', '.$page.' : et n\'écrit rien');

				FinancialYearLib::reopen(FinancialYearLib::getById($eFinancialYear['id']));

			}

			$this->restart();

		});

	}

	/**
	 * La course de deux clôtures : la seconde requête a lu l'exercice ouvert, et n'obtient le verrou qu'une fois l'exercice
	 * clos, ou clos puis rouvert. Rouvert, son statut est celui que la page avait lu : seule la date de clôture dit
	 * qu'une clôture est passée.
	 */
	public function testCloseOnAStaleYearIsRefused(): void {

		$this->eachTenue(function(string $accountingMode, string $taxSystem, string $accountingType, bool $hasVat, string $label) {

			foreach([
				'clos depuis' => [FALSE, FinancialYear::CLOSE, 'closedConcurrent'],
				'clos puis rouvert depuis' => [TRUE, FinancialYear::OPEN, 'closeReopened'],
			] as $state => [$isReopened, $status, $fail]) {

				$eFinancialYear = $this->stage($accountingMode, $taxSystem, $accountingType, $hasVat, FinancialYear::OPEN, NULL);
				$eFinancialYearStale = FinancialYearLib::getById($eFinancialYear['id']);

				$this->runPage('doClose', 'POST', ['id' => $eFinancialYear['id']]);

				if($isReopened) {
					FinancialYearLib::reopen(FinancialYearLib::getById($eFinancialYear['id']));
				}

				$this->assertEquals([$status, '2027-02-01'], $this->readState($eFinancialYear), $label.', '.$state.' : contrôle du décor');

				$written = $this->countWritten($eFinancialYear);
				$fw = new \FailWatch();

				$this->assertFalse(ClosingLib::closeFinancialYear($this->eStructure, $eFinancialYearStale), $label.', '.$state.' : la seconde clôture n\'aboutit pas');
				$this->assertTrue($fw->has('FinancialYear::'.$fail), $label.', '.$state.' : et le dit par un message');
				$this->assertEquals([], array_filter($fw->format(), fn(array $line) => $line[1] === NULL), $label.', '.$state.' : écrit à l\'écran');
				$this->assertEquals([$written, $status], [$this->countWritten($eFinancialYear), $this->readState($eFinancialYear)[0]], $label.', '.$state.' : rien n\'est écrit, l\'exercice ne bouge pas');

				$this->restart();

			}

		});

	}

	/**
	 * La refermeture refuse ce que la clôture refuse, bouton désactivé ou non : une opération bancaire sans écriture, et
	 * deux écritures déséquilibrées qui se compensent. Au livre des recettes, la clôture les accepte l'une et l'autre, et
	 * la refermeture aussi.
	 */
	public function testRecloseRefusesWhatTheClosingRefuses(): void {

		$this->eachTenue(function(string $accountingMode, string $taxSystem, string $accountingType, bool $hasVat, string $label) {

			$isCashReceipts = ($accountingMode === FinancialYear::CASH_RECEIPTS);

			foreach([
				'bankCashflow' => fn(FinancialYear $eFinancialYear) => $this->writeCashflow(),
				'unbalancedOperations' => fn(FinancialYear $eFinancialYear) => $this->writeUnbalanced($eFinancialYear),
			] as $key => $write) {

				$eFinancialYear = $this->stage($accountingMode, $taxSystem, $accountingType, $hasVat, FinancialYear::OPEN, '2027-01-20');

				$write($eFinancialYear);

				[$action] = $this->runPage('doReclose', 'POST', ['id' => $eFinancialYear['id']] + ($isCashReceipts ? ['confirmed' => '1'] : []));

				if($isCashReceipts) {

					$this->assertEquals(FinancialYear::CLOSE, $this->readState($eFinancialYear)[0], $label.', '.$key.' : refermé, comme la clôture l\'accepte, lu '.$this->getFail($action));

				} else {

					$this->assertTrue(str_contains($this->getUrl($action), '/financialYear/:reclose?'), $label.', '.$key.' : renvoyé vers la page de refermeture, lu '.$this->getUrl($action));
					$this->assertEquals([FinancialYear::OPEN, '2027-01-20'], $this->readState($eFinancialYear), $label.', '.$key.' : l\'exercice reste rouvert');

					[, $data] = $this->runPage('reclose', 'GET', ['id' => $eFinancialYear['id']]);

					$this->assertEquals([$key], array_column(array_filter($data->checks, fn(array $check) => $check['status'] === ClosingLib::STATUS_BLOCKING), 'key'), $label.', '.$key.' : la page nomme le point, et lui seul');

					// La page l'a jugé avant la transaction, le Lib le juge de nouveau sous le verrou
					$fail = NULL;

					try {
						ClosingLib::reclose(FinancialYearLib::getById($eFinancialYear['id']));
					} catch(\FailAction $action) {
						$fail = $this->getMessage($action);
					}

					$this->assertTrue(str_starts_with((string)$fail, 'L\'exercice n\'a pas été refermé'), $label.', '.$key.' : refusé aussi sous le verrou, par une phrase, lu '.$fail);
					$this->assertEquals(FinancialYear::OPEN, $this->readState($eFinancialYear)[0], $label.', '.$key.' : et l\'exercice reste rouvert');

				}

				$this->restart();

			}

		});

	}

	/**
	 * Ce qui ne se corrige plus n'empêche pas de refermer, comme à la clôture : des groupes déséquilibrés que la clôture a
	 * validés, ou repris d'un FEC, dont la balance reste équilibrée.
	 */
	public function testRecloseAcceptsUnbalancedGroupsNobodyCanCorrect(): void {

		foreach([
			'validés' => [\journal\JournalSetting::HASH_LETTER_WRITE, fn(FinancialYear $eFinancialYear) => \journal\OperationLib::setNumbers($eFinancialYear)],
			'repris d\'un FEC' => [\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, fn(FinancialYear $eFinancialYear) => NULL],
		] as $label => [$letter, $freeze]) {

			$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, '2027-01-20');

			$this->writeUnbalanced($eFinancialYear, $letter);
			$freeze($eFinancialYear);

			$this->assertEquals(2, count(array_merge(...array_values(ClosingLib::getUnbalancedGroups(\journal\OperationLib::getUnbalanced(new \Search(['financialYear' => $eFinancialYear]))[0])))), $label.' : contrôle du décor, deux groupes déséquilibrés');

			$this->runPage('doReclose', 'POST', ['id' => $eFinancialYear['id']]);

			$this->assertEquals(FinancialYear::CLOSE, $this->readState($eFinancialYear)[0], $label.' : l\'exercice se referme');

			$this->restart();

		}

	}

	/**
	 * « J'ai vérifié » sur la page de refermeture : la coche s'y lit au rechargement, le bouton propose alors de la
	 * retirer, et un montant qui bouge la périme.
	 */
	public function testCheckIsReadOnTheReclosePage(): void {

		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, '2027-01-20');

		FinancialYear::model()->update($eFinancialYear, ['legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL]);
		FinancialYearLib::deleteCache($this->eStructure);

		$writeMembers = function(float $amount) use($eFinancialYear): void {

			$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
			$this->writeLine($eFinancialYear, '616', $amount, \journal\Operation::DEBIT, $hash);
			$this->writeLine($eFinancialYear, '108', $amount, \journal\Operation::CREDIT, $hash);

		};

		$writeMembers(500.0);
		$this->writeUnbalanced($eFinancialYear);
		\journal\OperationLib::setNumbers($eFinancialYear);
		// Le point bloquant sans lequel la page de refermeture ne s'ouvre pas
		$this->writeCashflow();

		$keys = ['membersAccount', 'unbalancedOperations'];

		// Chaque point coché : son bouton, et la coche que la page lit
		$read = function() use($eFinancialYear, $keys): array {

			[, $data] = $this->runPage('reclose', 'GET', ['id' => $eFinancialYear['id']]);

			$html = $this->render($data, FinancialYear::ACCOUNTING, 'reclose');
			$checks = array_column($data->checks, NULL, 'key');
			$state = [];

			foreach($keys as $key) {
				preg_match('#post-check-key="'.$key.'" post-verified="([01])"#', $html, $match);
				$state[$key] = [$match[1] ?? NULL, $checks[$key]['checked'] !== NULL, $checks[$key]['checkedChanged']];
			}

			return $state;

		};

		$this->assertEquals(array_fill_keys($keys, ['1', FALSE, FALSE]), $read(), 'jamais cochés : les deux points proposent « J\'ai vérifié »');

		foreach($keys as $key) {
			[$action] = $this->runPage('doToggleCheck', 'POST', ['id' => $eFinancialYear['id'], 'checkKey' => $key, 'verified' => '1']);
			$this->assertEquals(\ReloadAction::class, $action::class, $key.' : la coche est enregistrée, lu '.$this->getFail($action));
		}

		$this->assertEquals(array_fill_keys($keys, ['0', TRUE, FALSE]), $read(), 'cochés : les deux points proposent « Je n\'ai pas vérifié »');

		$writeMembers(40.0);

		$this->assertEquals([['1', TRUE, TRUE], ['0', TRUE, FALSE]], array_values($read()), 'le 108 a bougé : sa coche est à refaire, l\'autre reste');

		$this->runPage('doToggleCheck', 'POST', ['id' => $eFinancialYear['id'], 'checkKey' => 'unbalancedOperations', 'verified' => '0']);

		$this->assertEquals(['1', FALSE, FALSE], $read()['unbalancedOperations'], 'coche retirée : le point propose de nouveau « J\'ai vérifié »');

	}

	/**
	 * Les deux sorties d'une opération bancaire que l'écran donne : la rapprocher de son écriture, reprise d'un FEC et déjà
	 * équilibrée, et la supprimer. L'exercice se referme ensuite, sans écriture de plus.
	 */
	public function testRecloseOnceTheBankIsTreated(): void {

		foreach([FinancialYear::ACCRUAL, FinancialYear::CASH] as $accountingType) {

			foreach([
				'rapprochée du FEC' => function(FinancialYear $eFinancialYear) {
					$this->assertEquals(1, \bank\FecAttachLib::attach(\bank\FecAttachLib::match($eFinancialYear)), 'l\'opération est rapprochée de son écriture');
				},
				'supprimée' => function(FinancialYear $eFinancialYear) {
					$eCashflow = \bank\CashflowLib::getById(\bank\Cashflow::model()->select('id')->whereMemo('PRLV ASSURANCE')->getValue('id'));
					$this->assertTrue($eCashflow->acceptDelete(), 'l\'opération peut être supprimée sur un exercice rouvert');
					\bank\CashflowLib::deleteCasfhlow($eCashflow);
				},
			] as $label => $treat) {

				$label = $accountingType.', '.$label;
				$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE, $accountingType, FALSE, FinancialYear::OPEN, '2027-01-20');

				$this->writeCashflow();

				$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_FEC_IMPORT);
				$this->writeLine($eFinancialYear, '616', 84.0, \journal\Operation::DEBIT, $hash, '2026-10-12');
				$this->writeLine($eFinancialYear, '512', 84.0, \journal\Operation::CREDIT, $hash, '2026-10-12');

				$treat($eFinancialYear);

				$nOperation = \journal\Operation::model()->whereFinancialYear($eFinancialYear)->count();

				[$action] = $this->runPage('doReclose', 'POST', ['id' => $eFinancialYear['id']]);

				$this->assertEquals(FinancialYear::CLOSE, $this->readState($eFinancialYear)[0], $label.' : l\'exercice se referme, lu '.$this->getUrl($action));
				$this->assertEquals($nOperation, \journal\Operation::model()->whereFinancialYear($eFinancialYear)->count(), $label.' : sans écriture de plus');

				$this->restart();

			}

		}

	}

	/**
	 * Le 108 d'une société n'empêche pas de clôturer : il n'empêche pas de refermer non plus. Celui d'une entreprise
	 * individuelle, que la clôture vire au capital, continue de refuser une refermeture qui ne l'écrirait pas.
	 */
	public function testMembersAccountFollowsTheLegalForm(): void {

		foreach([
			'société' => [\structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL, FinancialYear::CLOSE],
			'entreprise individuelle' => [\structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL, FinancialYear::OPEN],
		] as $label => [$legalCategory, $status]) {

			foreach([FinancialYear::ACCRUAL, FinancialYear::CASH] as $accountingType) {

				$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, $accountingType, FALSE, FinancialYear::OPEN, '2027-01-20');

				FinancialYear::model()->update($eFinancialYear, ['legalCategory' => $legalCategory]);
				FinancialYearLib::deleteCache($this->eStructure);

				$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
				$this->writeLine($eFinancialYear, '616', 500.0, \journal\Operation::DEBIT, $hash);
				$this->writeLine($eFinancialYear, '108', 500.0, \journal\Operation::CREDIT, $hash);

				$this->runPage('doReclose', 'POST', ['id' => $eFinancialYear['id']]);

				$this->assertEquals([$status, 500.0], [$this->readState($eFinancialYear)[0], \journal\OperationLib::getMembersAccountValue($eFinancialYear)], $label.', '.$accountingType.' : l\'exercice, et le 108 que rien ne vire');

				$this->restart();

			}

		}

	}

	/** Un point bloquant à l'écran désactive « Refermer », comme « Clôturer », avant que le serveur ait à refuser. */
	public function testBlockingCheckDisablesReclose(): void {

		foreach([
			'aucun point' => [NULL, fn() => NULL],
			'opération bancaire sans écriture' => ['bankCashflow', fn(FinancialYear $eFinancialYear) => $this->writeCashflow()],
			'écritures déséquilibrées qui se compensent' => ['unbalancedOperations', fn(FinancialYear $eFinancialYear) => $this->writeUnbalanced($eFinancialYear)],
		] as $label => [$key, $write]) {

			$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, '2027-01-20');

			$write($eFinancialYear);

			if($key !== NULL) {
				$this->assertEquals(ClosingLib::STATUS_BLOCKING, $this->readCheck($eFinancialYear, $key)['status'] ?? NULL, $label.' : le point bloque');
			}

			[, $data] = $this->runPage('close', 'GET', ['id' => $eFinancialYear['id']]);

			$html = $this->render($data, FinancialYear::ACCOUNTING);

			$this->assertEquals(1, preg_match('#<button[^>]*data-waiter="Refermeture[^>]*>#', $html, $match), $label.' : un seul bouton');
			$this->assertEquals($key !== NULL, str_contains($match[0] ?? '', 'disabled="disabled"'), $label.' : désactivé quand un point bloque, lu '.($match[0] ?? ''));
			$this->assertEquals($key !== NULL, str_contains($html, 'Traitez d\'abord les points bloquants. Les écritures ajoutées'), $label.' : l\'étape dit pourquoi');

			$this->restart();

		}

	}

	/** Un exercice en cours, que l'écran ne propose pas de clôturer, garde le refus d'une requête fabriquée. */
	public function testOngoingCloseStaysRefused(): void {

		$this->setClock('2026-06-15 10:00:00');

		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, TRUE, FinancialYear::OPEN, NULL);

		[$action] = $this->runPage('doClose', 'POST', ['id' => $eFinancialYear['id']]);

		$this->assertEquals(\NotExpectedAction::class, $action::class, 'aucun message ne dirait vrai');

	}

	/** Refermer, puis recharger la page de refermeture : la synthèse chaque fois, avec le message de l'état. */
	public function testReclose(): void {

		$this->eachTenue(function(string $accountingMode, string $taxSystem, string $accountingType, bool $hasVat, string $label) {

			$eFinancialYear = $this->stage($accountingMode, $taxSystem, $accountingType, $hasVat, FinancialYear::OPEN, '2027-01-20');
			$isCashReceipts = ($accountingMode === FinancialYear::CASH_RECEIPTS);

			[$action] = $this->runPage('doReclose', 'POST', ['id' => $eFinancialYear['id']] + ($isCashReceipts ? ['confirmed' => '1'] : []));

			$this->assertEquals(\RedirectAction::class, $action::class, $label.' : la refermeture rend la synthèse');
			$this->assertTrue(str_ends_with($this->getUrl($action), '/etats-financiers/?success=financialYear\\FinancialYear::'.($isCashReceipts ? 'recloseCashReceipts' : 'reclose')), $label.' : avec sa réussite, lu '.$this->getUrl($action));
			$this->assertEquals([FinancialYear::CLOSE, '2027-01-20'], $this->readState($eFinancialYear), $label.' : l\'exercice est refermé, à la date de sa clôture');

			FinancialYearLib::deleteCache($this->eStructure);

			[$action] = $this->runPage('reclose', 'GET', ['id' => $eFinancialYear['id']]);

			$this->assertEquals(\RedirectAction::class, $action::class, $label.' : la page de refermeture rechargée rend la synthèse');
			$this->assertTrue(str_ends_with($this->getUrl($action), '/etats-financiers/?error=financialYear\\FinancialYear::alreadyClosed'), $label.' : avec son message, lu '.$this->getUrl($action));

		});

		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, TRUE, FinancialYear::OPEN, NULL);

		[$action] = $this->runPage('reclose', 'GET', ['id' => $eFinancialYear['id']]);

		$this->assertEquals(\NotExpectedAction::class, $action::class, 'un exercice jamais clos n\'a pas de page de refermeture');

	}

	/**
	 * Une dotation saisie à la main sur un exercice rouvert, en face d'une fiche que la clôture n'a pas dotée : le point
	 * est levé, et la refermeture n'écrit aucune dotation. La supprimer effacerait donc la seule, et le texte ne le
	 * demande plus que si le bien en a une autre.
	 */
	public function testManualAmortizationMayBeTheOnlyOne(): void {

		foreach([[NULL, TRUE], ['2027-01-20', FALSE]] as [$closeDate, $isToDelete]) {

			$label = ($closeDate === NULL) ? 'jamais clos' : 'rouvert';
			$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, TRUE, FinancialYear::OPEN, $closeDate);

			$check = ['key' => 'manualAmortization', 'cOperation' => new \Collection([new \journal\Operation(['id' => 1])]), 'cOperationDuplicate' => new \Collection()];

			$title = FinancialYearUi::getCheckTitle($check + ['status' => ClosingLib::STATUS_WATCH], $eFinancialYear);
			$detail = FinancialYearUi::getCheckDetail($check + ['status' => ClosingLib::STATUS_WATCH], $eFinancialYear);

			$this->assertEquals($isToDelete, str_contains($title, 'à annuler'), $label.' : le titre');
			$this->assertEquals($isToDelete, str_contains($detail, 'Ce que la clôture écrira'), $label.' : la section des écritures de la clôture');
			$this->assertEquals($isToDelete === FALSE, str_contains($detail, 'Gardez celle que vous avez saisie'), $label.' : à garder si elle est seule');

		}

	}

	/** Le même cas joué sur une fiche et une écriture réelles, jusqu'à la refermeture. */
	public function testRecloseWritesNoAmortization(): void {

		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, '2027-01-20');

		$eAsset = \asset\AssetFixtureTest::asset($eFinancialYear, ['acquisitionVat' => FALSE]);
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([['68112', \journal\Operation::DEBIT], ['28154', \journal\Operation::CREDIT]] as [$class, $type]) {

			\journal\OperationLib::createFromValues([
				'vatRule' => NULL,
				'financialYear' => $eFinancialYear['id'],
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => $eFinancialYear['endDate'],
				'description' => 'Dotation du motoculteur',
				'amount' => 240.0,
				'type' => $type,
				'hash' => $hash,
			]);

		}

		$checks = array_column(ClosingLib::getChecks($this->eStructure, $eFinancialYear, ClosingLib::getChecksData($this->eStructure, $eFinancialYear)), NULL, 'key');

		$this->assertTrue(array_key_exists('manualAmortization', $checks), 'le point est levé : la fiche n\'a pas de dotation');

		$count = fn() => \journal\Operation::model()->whereFinancialYear($eFinancialYear)->count();
		$before = $count();

		[$action] = $this->runPage('doReclose', 'POST', ['id' => $eFinancialYear['id']]);

		$this->assertEquals(\RedirectAction::class, $action::class, 'la refermeture passe');
		$this->assertEquals([FinancialYear::CLOSE, '2027-01-20'], $this->readState($eFinancialYear), 'l\'exercice est refermé');
		$this->assertEquals($before, $count(), 'aucune écriture de plus');
		$this->assertEquals(0, \asset\Amortization::model()->whereAsset($eAsset)->count(), 'aucune dotation pour la fiche : la saisie est la seule');

	}

	/**
	 * Un achat passé en charge et figé par la clôture, qui est une immobilisation. Ce que dit le point sur un exercice
	 * rouvert, joué de bout en bout : l'écriture d'origine se refuse, une nouvelle passe le montant au compte 2, la fiche
	 * naît d'elle, et la refermeture n'enregistre aucune dotation. L'achat d'origine reste dans la liste.
	 */
	public function testAssetOfAValidatedPurchase(): void {

		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, NULL);
		$this->writeManual($eFinancialYear, '6063', '401', 800.0, FALSE);

		$eFinancialYear = $this->closeAndReopen('Tracteur d\'avant la clôture');

		$getPurchases = fn() => $this->readCheck($eFinancialYear, 'hiddenAsset')['cOperation']->find(fn(\journal\Operation $eOperation) => (float)$eOperation['amount'] === 800.0);

		$eOperationPurchase = $getPurchases()->first();

		$this->assertEquals('validated', $eOperationPurchase->getWriteRefusal(), 'l\'achat d\'avant la clôture ne se modifie plus');

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$this->writeLine($eFinancialYear, '215', 800.0, \journal\Operation::DEBIT, $hash);
		$this->writeLine($eFinancialYear, '6063', 800.0, \journal\Operation::CREDIT, $hash);

		$eOperation = $this->readCheck($eFinancialYear, 'missingAsset')['cOperation']->find(fn(\journal\Operation $eOperation) => $eOperation['hash'] === $hash)->first();

		$this->assertTrue($eOperation->acceptCreateAsset(), 'la nouvelle ligne au débit du compte 2 accepte une fiche');

		$eAsset = $this->createAssetFrom($eFinancialYear, $eOperation);

		$this->assertEquals(1, \journal\OperationAsset::model()->whereAsset($eAsset)->whereOperation($eOperation)->count(), 'la fiche est liée à la nouvelle écriture');
		$this->assertEquals([$eOperationPurchase['id']], $getPurchases()->getColumn('id'), 'l\'achat d\'origine reste dans la liste');

		$count = fn() => \journal\Operation::model()->whereFinancialYear($eFinancialYear)->count();
		$before = $count();

		[$action] = $this->runPage('doReclose', 'POST', ['id' => $eFinancialYear['id']]);

		$this->assertEquals([FinancialYear::CLOSE, '2027-02-01'], $this->readState($eFinancialYear), 'l\'exercice est refermé, lu '.$action::class.' '.$this->getFail($action));
		$this->assertEquals([$before, 0], [$count(), \asset\Amortization::model()->whereAsset($eAsset)->count()], 'aucune dotation à la refermeture, comme l\'écran le dit');

	}

	/**
	 * Le même achat sur un exercice jamais clos, validé en cours d'année : la clôture enregistre la dotation de la fiche
	 * créée depuis la nouvelle écriture, d'après les dates de cette fiche.
	 */
	public function testAssetOfAValidatedPurchaseAtTheFirstClosing(): void {

		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, NULL);

		$this->writeManual($eFinancialYear, '6063', '401', 800.0, FALSE);
		\journal\OperationLib::lockUntilDate($eFinancialYear, $eFinancialYear['endDate'], NULL);

		$getPurchases = fn() => $this->readCheck($eFinancialYear, 'hiddenAsset')['cOperation']->find(fn(\journal\Operation $eOperation) => (float)$eOperation['amount'] === 800.0);

		$eOperationPurchase = $getPurchases()->first();

		$this->assertEquals(['validated', FALSE], [$eOperationPurchase->getWriteRefusal(), $eOperationPurchase->acceptUpdate()], 'l\'achat validé ne se modifie plus, sans aucune clôture');

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$this->writeLine($eFinancialYear, '215', 800.0, \journal\Operation::DEBIT, $hash);
		$this->writeLine($eFinancialYear, '6063', 800.0, \journal\Operation::CREDIT, $hash);

		$eAsset = $this->createAssetFrom($eFinancialYear, $this->readCheck($eFinancialYear, 'missingAsset')['cOperation']->find(fn(\journal\Operation $eOperation) => $eOperation['hash'] === $hash)->first());

		$this->assertEquals([$eOperationPurchase['id']], $getPurchases()->getColumn('id'), 'l\'achat d\'origine reste dans la liste');

		[$action] = $this->runPage('doClose', 'POST', ['id' => $eFinancialYear['id']]);

		$this->assertEquals([FinancialYear::CLOSE, '2027-02-01'], $this->readState($eFinancialYear), 'l\'exercice est clos, lu '.$action::class.' '.$this->getFail($action));
		$this->assertEquals([160.0], array_map(floatval(...), \asset\Amortization::model()->select('amount')->whereAsset($eAsset)->getColumn('amount')), 'la clôture enregistre la dotation d\'une année sur cinq');

	}

	/**
	 * Une dotation saisie à la main et validée avant la première clôture : elle ne se supprime plus, l'écriture inverse
	 * l'annule, et seule reste celle que la clôture enregistre.
	 */
	public function testValidatedManualAmortizationIsReversed(): void {

		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, NULL);

		\asset\AssetFixtureTest::asset($eFinancialYear, ['acquisitionVat' => FALSE, 'value' => 5000.0, 'residualValue' => 0.0, 'description' => 'Serre']);

		$getCharge = fn() => (float)array_sum(\journal\Operation::model()
			->select(['type', 'amount'])
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel('LIKE', '68112%')
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => ($eOperation['type'] === \journal\Operation::DEBIT) ? (float)$eOperation['amount'] : - (float)$eOperation['amount']));

		$before = $getCharge();

		$this->writeManual($eFinancialYear, '68112', '28154', 1000.0, FALSE);
		\journal\OperationLib::lockUntilDate($eFinancialYear, $eFinancialYear['endDate'], NULL);

		$check = $this->readCheck($eFinancialYear, 'manualAmortization');

		$this->assertEquals([FALSE], array_unique($check['cOperation']->makeArray(fn(\journal\Operation $eOperation) => $eOperation->acceptDelete())), 'validée, elle ne se supprime plus');

		$this->writeManual($eFinancialYear, '68112', '28154', 1000.0, TRUE);

		$this->assertEquals($before, $getCharge(), 'l\'écriture inverse annule la dotation saisie');
		$this->assertEquals(NULL, $this->readCheck($eFinancialYear, 'manualAmortization'), 'plus rien à annuler, le point n\'est plus levé');

		[$action] = $this->runPage('doClose', 'POST', ['id' => $eFinancialYear['id']]);

		$this->assertEquals([FinancialYear::CLOSE, '2027-02-01'], $this->readState($eFinancialYear), 'l\'exercice est clos, lu '.$action::class.' '.$this->getFail($action));
		$this->assertEquals($before + 1000.0, $getCharge(), 'une seule dotation : celle de la clôture');

	}

	/**
	 * Une saisie et son écriture inverse sortent toutes les deux de la liste, à la première clôture comme sur un exercice
	 * rouvert. L'inverse se juge sur l'écriture entière : une ligne qui manque, un autre compte ou un autre montant laisse
	 * la saisie dans la liste. Une ligne dans l'autre sens n'y est jamais, seule ou non. Sur un exercice rouvert, une
	 * dotation compensée au même compte ne lève déjà plus le point (`AmortizationLib::compareManual()`).
	 */
	public function testReversedManualEntriesLeaveTheList(): void {

		$getEntry = fn(string $debit, string $credit, float $amount) => [[$debit, $amount, \journal\Operation::DEBIT], [$credit, $amount, \journal\Operation::CREDIT]];

		$amortization = $getEntry('68112', '28154', 800.0);
		$amortizationReversed = $getEntry('28154', '68112', 800.0);
		$amortizationOfTwoAssets = [['68112', 1300.0, \journal\Operation::DEBIT], ['28154', 800.0, \journal\Operation::CREDIT], ['28154', 500.0, \journal\Operation::CREDIT]];
		$grant = $getEntry('139', '747', 800.0);
		$depreciation = $getEntry('6816', '291', 300.0);

		// Les saisies, dans l'ordre, puis le rang de celles que la carte montre encore : jamais clos, rouvert. NULL, sans carte
		$cases = [
			'une dotation seule' => ['manualAmortization', [$amortization], [0], [0]],
			'une dotation et son inverse' => ['manualAmortization', [$amortization, $amortizationReversed], NULL, NULL],
			'deux dotations et une inverse' => ['manualAmortization', [$amortization, $amortization, $amortizationReversed], [1], [1]],
			'deux dotations et deux inverses' => ['manualAmortization', [$amortization, $amortization, $amortizationReversed, $amortizationReversed], NULL, NULL],
			'une inverse sans sa ligne de charge' => ['manualAmortization', [$amortization, [$amortizationReversed[0]]], [0], NULL],
			'une inverse à un autre compte de charge' => ['manualAmortization', [$amortization, $getEntry('28154', '6871', 800.0)], [0], NULL],
			'une inverse d\'un autre montant' => ['manualAmortization', [$amortization, $getEntry('28154', '68112', 799.0)], [0], [0]],
			'la sortie d\'un autre bien' => ['manualAmortization', [$amortization, $getEntry('28154', '2154', 800.0)], [0], NULL],
			'une dotation de deux biens, un seul annulé' => ['manualAmortization', [$amortizationOfTwoAssets, $amortizationReversed], [0], [0]],
			'une inverse seule' => ['manualAmortization', [$amortizationReversed], NULL, NULL],
			'une quote-part de subvention' => ['manualAmortization', [$grant], [0], [0]],
			'une quote-part et son inverse' => ['manualAmortization', [$grant, $getEntry('747', '139', 800.0)], NULL, NULL],
			'une quote-part et le solde de sa subvention' => ['manualAmortization', [$grant, $getEntry('131', '139', 800.0)], [0], NULL],
			'l\'inverse d\'une quote-part, seule' => ['manualAmortization', [$getEntry('747', '139', 800.0)], NULL, NULL],
			'une dépréciation seule' => ['manualDepreciation', [$depreciation], [0], [0]],
			'une dépréciation et son inverse' => ['manualDepreciation', [$depreciation, $getEntry('291', '6816', 300.0)], NULL, NULL],
			'une dépréciation et sa reprise au 7816' => ['manualDepreciation', [$depreciation, $getEntry('291', '7816', 300.0)], [0], [0]],
			'une reprise au 7816 seule' => ['manualDepreciation', [$getEntry('291', '7816', 300.0)], NULL, NULL],
			'l\'inverse d\'une dépréciation, seule' => ['manualDepreciation', [$getEntry('291', '6816', 300.0)], NULL, NULL],
			'deux dépréciations et une inverse' => ['manualDepreciation', [$depreciation, $depreciation, $getEntry('291', '6816', 300.0)], [1], [1]],
		];

		foreach(['jamais clos', 'rouvert'] as $state) {

			$this->restart();

			if($state === 'jamais clos') {
				$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, NULL);
				\asset\AssetFixtureTest::asset($eFinancialYear, ['acquisitionVat' => FALSE, 'value' => 5000.0, 'residualValue' => 0.0, 'description' => 'Serre']);
			} else {
				$eFinancialYear = $this->closeAndReopen('Serre');
			}

			foreach($cases as $case => [$key, $entries, $keptOpen, $keptReopened]) {

				$label = $case.', '.$state;
				$kept = ($state === 'jamais clos') ? $keptOpen : $keptReopened;
				$hashes = [];

				foreach($entries as $lines) {

					$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

					foreach($lines as [$class, $amount, $type]) {
						$this->writeLine($eFinancialYear, $class, $amount, $type, $hash);
					}

					$hashes[] = $hash;

				}

				$check = $this->readCheck($eFinancialYear, $key);

				$this->assertEquals(
					$kept,
					($check === NULL) ? NULL : array_values(array_intersect_key(array_keys($hashes), array_intersect($hashes, $check['cOperation']->getColumn('hash')))),
					$label.' : les saisies que la carte montre encore'
				);

				\journal\Operation::model()->whereHash('IN', $hashes)->delete();

			}

		}

	}

	/** Les écritures entières ne sont relues que si un compte de la liste a des lignes dans les deux sens. */
	public function testReversedEntriesAreReadOnlyWhenNeeded(): void {

		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, NULL);
		$remove = new \ReflectionMethod(ClosingLib::class, 'removeReversed');

		// Une dotation est au crédit du 28, une quote-part de subvention au débit du 139 : ce ne sont pas deux sens opposés
		$this->writeManual($eFinancialYear, '68112', '28154', 800.0, FALSE);
		$this->writeManual($eFinancialYear, '139', '747', 800.0, FALSE);

		$cOperation = \journal\OperationLib::getAmortizationWithoutAsset($eFinancialYear);

		$this->assertEquals(2, $cOperation->count(), 'décor : une dotation et une quote-part');
		$this->assertEquals(0, $this->countQueries(fn() => $remove->invoke(NULL, $cOperation)), 'aucune inverse possible, aucune requête');

		$this->writeManual($eFinancialYear, '68112', '28154', 800.0, TRUE);

		$cOperation = \journal\OperationLib::getAmortizationWithoutAsset($eFinancialYear);

		$this->assertEquals(1, $this->countQueries(fn() => $remove->invoke(NULL, $cOperation)), 'une seule requête sinon');
		$this->assertEquals(['13900000'], array_values($remove->invoke(NULL, $cOperation)->getColumn('accountLabel')), 'la quote-part reste');

	}

	/**
	 * La clôture a tout doté, l'exercice est rouvert, et la même dotation est saisie à la main : elle est comptée deux
	 * fois, et plus aucune fiche n'attend de dotation pour le dire. Annulée d'abord par l'écriture inverse, ou effacée,
	 * celle de la clôture ne compte plus : la saisie est la seule.
	 */
	public function testManualAmortizationAfterClosing(): void {

		foreach([
			'saisie en plus' => [NULL, [[1000.0, FALSE]], 1, 'dotation en double, ou bien sans fiche'],
			'saisie deux fois' => [NULL, [[1000.0, FALSE], [1000.0, FALSE]], 1, 'dotation saisie à la main'],
			'autre montant' => [NULL, [[400.0, FALSE]], 0, 'dotation saisie à la main'],
			'saisie en plus et un autre montant' => [NULL, [[1000.0, FALSE], [400.0, FALSE]], 1, 'dotation saisie à la main'],
			'annulée puis ressaisie' => [NULL, [[1000.0, TRUE], [1000.0, FALSE]], NULL, NULL],
			'saisie en plus puis annulée' => [NULL, [[1000.0, FALSE], [1000.0, TRUE]], NULL, NULL],
			'annulée puis ressaisie d\'un autre montant' => [NULL, [[1000.0, TRUE], [900.0, FALSE]], NULL, 'écriture à passer en comptabilité'],
			'annulée puis ressaisie plus haut' => [NULL, [[1000.0, TRUE], [1100.0, FALSE]], NULL, 'dotation saisie à la main'],
			'effacée puis ressaisie' => ['effacée', [[1000.0, FALSE]], NULL, NULL],
			'aucune saisie' => [NULL, [], NULL, NULL],
		] as $label => [$closing, $entries, $nDuplicate, $origin]) {

			$eFinancialYear = $this->closeAndReopen('Tunnel '.$label);

			if($closing === 'effacée') {
				$this->eraseClosingAmortization($eFinancialYear);
			}

			foreach($entries as [$amount, $isReversed]) {
				$this->writeManual($eFinancialYear, '68112', '28154', $amount, $isReversed);
			}

			$check = $this->readCheck($eFinancialYear, 'manualAmortization');

			$this->assertEquals($nDuplicate !== NULL, $check !== NULL, $label.' : le point');

			if($check !== NULL) {

				$title = FinancialYearUi::getCheckTitle($check, $eFinancialYear);
				$detail = FinancialYearUi::getCheckDetail($check, $eFinancialYear);

				$this->assertEquals($nDuplicate, $check['cOperationDuplicate']->count(), $label.' : le nombre de doublons');
				$this->assertEquals($nDuplicate > 0, ClosingLib::hasSignatureChanged(ClosingLib::getCheckSignature(['cOperationDuplicate' => new \Collection()] + $check), ClosingLib::getCheckSignature($check)), $label.' : « J\'ai vérifié » posé avant la clôture retombe sur un doublon');
				$this->assertFalse(str_contains($title, 'à annuler'), $label.' : le titre ne demande pas d\'annuler');
				$this->assertEquals($nDuplicate > 0, str_contains($detail, 'Vérifiez si elle concerne le même bien'), $label.' : la dotation semblable est signalée');
				$this->assertTrue(str_contains($detail, 'Si une dotation du même bien a déjà été enregistrée à la clôture, supprimez'), $label.' : même bien, à supprimer');
				$this->assertTrue(str_contains($detail, 'Gardez celle'), $label.' : autre bien, à garder');
				$this->assertTrue(str_contains($detail, 'n\'en tient donc pas compte'), $label.' : et sa fiche n\'en tient pas compte');

			}

			$this->assertGap($eFinancialYear, $origin, $label);

			[$action] = $this->runPage('doReclose', 'POST', ['id' => $eFinancialYear['id']]);

			$this->assertEquals(\RedirectAction::class, $action::class, $label.' : le point ne bloque pas la refermeture');

			$this->restart();

		}

	}

	/**
	 * Une fiche ajoutée depuis la clôture, et sa dotation passée à la main comme l'écran le demande : la fiche existe, et
	 * l'écart ne demande pas de la créer. Une ligne que la saisie n'explique pas garde ce conseil.
	 */
	public function testAmortizationGapOfAddedAsset(): void {

		$eFinancialYear = $this->closeAndReopen('Pulvérisateur');
		$this->addWithoutExcess($eFinancialYear, 'Herse');
		$this->writeManual($eFinancialYear, '68112', '28154', 800.0, FALSE);

		$this->assertGap($eFinancialYear, 'dotation saisie à la main', 'fiche ajoutée et dotée à la main');

		// Datée du premier jour, une ligne est un à-nouveau, et non une saisie (`OperationLib::getAmortizationWithoutAsset()`)
		$this->writeManual($eFinancialYear, '68112', '28154', 300.0, FALSE);
		\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereAmount(300.0)
			->update(['date' => $eFinancialYear['startDate']]);

		$this->assertGap($eFinancialYear, 'fiche à créer au registre', 'un à-nouveau de plus que les fiches');

	}

	/**
	 * Deux tunnels du même prix, l'un doté par sa fiche à la clôture, l'autre sans fiche. La dotation saisie pour le
	 * second lui est due : ni le point ni l'écart ne demandent de la supprimer sans condition.
	 */
	public function testManualAmortizationOfTwinAsset(): void {

		$eFinancialYear = $this->closeAndReopen('Tunnel nord');

		$this->writeManual($eFinancialYear, '68112', '28154', 1000.0, FALSE);

		$check = $this->readCheck($eFinancialYear, 'manualAmortization');
		$detail = FinancialYearUi::getCheckDetail($check, $eFinancialYear);

		$this->assertEquals("Vérifier 1 dotation aux amortissements saisie manuellement", FinancialYearUi::getCheckTitle($check, $eFinancialYear), 'le titre fait vérifier');
		$this->assertTrue(str_contains($detail, 'Gardez celle que vous avez saisie si le bien n\'en a pas d\'autre sur l\'exercice, et créez la fiche de ce bien'), 'la dotation du tunnel sans fiche est à garder');
		$this->assertFalse(str_contains($detail, 'saisi une dotation en double'), 'le doublon n\'est pas affirmé');

		$detail = FinancialYearUi::getCheckDetail($this->readCheck($eFinancialYear, 'assetAmortization'), $eFinancialYear);

		$this->assertTrue(str_contains($detail, 'supprimez celle que vous avez saisie') and str_contains($detail, 'Si elle concerne un autre bien, gardez-la'), 'l\'écart donne les deux cas');

	}

	/**
	 * Le dérogatoire d'une résiduelle, sur un exercice rouvert. Une fiche dotée par la clôture n'a plus rien à constater.
	 * Une fiche ajoutée depuis lève le point, et la refermeture n'enregistre rien pour elle, même entrée en dérogatoire
	 * par « Modifier » : le point fait passer l'écriture, et reste levé une fois passée.
	 */
	public function testExcessMissingAfterClosing(): void {

		$eFinancialYear = $this->closeAndReopen('Pulvérisateur', residualValue: 1000.0);

		$this->assertEquals(NULL, $this->readCheck($eFinancialYear, 'excessMissing'), 'la fiche dotée à la clôture ne lève pas le point');

		foreach(['écriture passée', 'fiche modifiée'] as $label) {

			$this->restart();

			$isUpdated = ($label === 'fiche modifiée');
			$eFinancialYear = $this->closeAndReopen('Pulvérisateur');
			$eAsset = $this->addWithoutExcess($eFinancialYear, 'Herse');

			$check = $this->readCheck($eFinancialYear, 'excessMissing');

			$this->assertEquals(200.0, $check['amount'] ?? NULL, $label.' : 1 000 au fiscal, 800 en comptabilité');

			$detail = FinancialYearUi::getCheckDetail($check, $eFinancialYear);

			$this->assertFalse(str_contains($detail, 'la clôture écrira'), $label.' : aucune écriture n\'est promise');
			$this->assertTrue(str_contains($detail, 'Aucune dotation ne sera enregistrée à la refermeture'), $label.' : la refermeture n\'écrit rien');
			$this->assertTrue(str_contains($detail, 'au débit du compte 68725 et au crédit du compte 145'), $label.' : l\'écriture à passer est dite');
			$this->assertTrue(str_contains($detail, 'L\'écriture de l\'amortissement dérogatoire ne sera rattachée à aucune fiche.'), $label.' : l\'écriture reste hors de la fiche');
			$this->assertTrue(str_contains($detail, 'passez l\'écriture inverse, au débit du compte 145 et au crédit du compte 78725'), $label.' : la reprise à la sortie est à passer');
			$this->assertFalse(str_contains($detail, 'Ne la passez pas'), $label.' : une fiche sans date de reprise ne peut pas recevoir le solde');
			$this->assertFalse(str_contains($this->renderCheck($eFinancialYear, $check), '/asset/:update'), $label.' : la modification de la fiche n\'est pas proposée');

			if($isUpdated) {
				\asset\AssetLib::update(\asset\AssetLib::getById($eAsset['id']), ['isExcess']);
			} else {
				\account\AccountLib::getOrCreateFromGeneric(\account\AccountSetting::EXCESS_AMORTIZATION_CHARGE_CLASS, $eFinancialYear);
				$this->writeManual($eFinancialYear, '68725', '145', 200.0, FALSE);
			}

			$this->assertEquals($isUpdated ? NULL : 200.0, $this->readCheck($eFinancialYear, 'excessMissing')['amount'] ?? NULL, $label.' : le point ensuite');

			[$action] = $this->runPage('doReclose', 'POST', ['id' => $eFinancialYear['id']]);

			$this->assertEquals(\RedirectAction::class, $action::class, $label.' : l\'exercice se referme');
			$this->assertEquals($isUpdated ? 0 : 1, \journal\Operation::model()->whereAccountLabel('LIKE', '145%')->whereFinancialYear($eFinancialYear)->count(), $label.' : la refermeture n\'enregistre aucun dérogatoire');
			$this->assertEquals(0, \asset\Amortization::model()->whereAsset($eAsset)->count(), $label.' : ni aucune dotation');

		}

	}

	/** À la première clôture, l'écriture porte la fiche et la sortie la reprend : la reprise à passer n'est dite que sur un exercice rouvert. */
	public function testExcessRecoveryIsOnlyForReopened(): void {

		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, NULL);
		$this->addWithoutExcess($eFinancialYear, 'Herse');

		$detail = FinancialYearUi::getCheckDetail($this->readCheck($eFinancialYear, 'excessMissing'), $eFinancialYear);

		$this->assertTrue(str_contains($detail, 'Cette immobilisation a une valeur résiduelle'), 'jamais clos : le point est levé');
		$this->assertFalse(str_contains($detail, '78725'), 'jamais clos : aucune reprise à passer');

		$this->restart();

		$eFinancialYear = $this->closeAndReopen('Pulvérisateur');
		$this->addWithoutExcess($eFinancialYear, 'Herse');
		$this->addWithoutExcess($eFinancialYear, 'Rouleau');

		$check = $this->readCheck($eFinancialYear, 'excessMissing');
		$detail = FinancialYearUi::getCheckDetail($check, $eFinancialYear);

		$this->assertEquals(2, $check['cAssetExcessMissing']->count(), 'rouvert : deux fiches à constater');
		$this->assertTrue(str_contains($detail, 'l\'une de ces immobilisations, passez l\'écriture inverse de son amortissement dérogatoire, au débit du compte 145 et au crédit du compte 78725, après avoir créé le compte 78725 s\'il manque'), 'rouvert : la reprise de chaque fiche est à passer');
		$this->assertFalse(str_contains($detail, 'Ne la passez pas'), 'rouvert : aucune des deux fiches ne peut recevoir le solde');

	}

	/**
	 * Une fiche reprise d'un autre logiciel peut recevoir le solde du dérogatoire, et sa sortie le reprend alors
	 * d'elle-même : l'écriture inverse passée en plus le reprendrait deux fois.
	 */
	public function testExcessRecoveryOfResumedAsset(): void {

		$eFinancialYear = $this->closeAndReopen('Pulvérisateur');
		$eAsset = $this->addWithoutExcess($eFinancialYear, 'Herse', ['startDate' => '2025-01-01', 'acquisitionDate' => '2025-01-01', 'resumeDate' => '2026-01-01', 'economicAmortization' => 800.0]);

		$this->assertEquals('2026-01-01', $eAsset['resumeDate'], 'la fiche porte sa date de reprise');

		$check = $this->readCheck($eFinancialYear, 'excessMissing');

		$this->assertEquals([$eAsset['id']], $check['cAssetExcessMissing']->getIds(), 'la fiche reprise est à constater');
		$this->assertTrue(str_contains(FinancialYearUi::getCheckDetail($check, $eFinancialYear), 'Ne la passez pas si vous avez indiqué son montant sur la fiche, dans « Solde des amortissements dérogatoires à la reprise »'), 'une fiche reprise : l\'exception est dite');

		$this->addWithoutExcess($eFinancialYear, 'Rouleau');

		$this->assertTrue(str_contains(FinancialYearUi::getCheckDetail($this->readCheck($eFinancialYear, 'excessMissing'), $eFinancialYear), 'Ne la passez pas si vous avez indiqué son montant sur la fiche de cette immobilisation, dans « Solde'), 'une seule reprise sur deux : l\'exception est dite');

	}

	/**
	 * L'écriture que demande le dérogatoire à constater n'a pas de fiche : le point du 145 sans fiche conseillerait autre
	 * chose sur le montant même qui vient d'être demandé. Il se tait sur ce montant, et sur un exercice rouvert seulement.
	 */
	public function testExpectedExcessIsNotOrphan(): void {

		foreach([
			'montant demandé' => [[200.0], NULL],
			'un centime de plus' => [[200.01], 200.01],
			'montant demandé et autre solde' => [[200.0, 300.0], 500.0],
		] as $label => [$amounts, $orphan]) {

			$eFinancialYear = $this->closeAndReopen('Pulvérisateur');
			$this->addWithoutExcess($eFinancialYear, 'Herse');
			\account\AccountLib::getOrCreateFromGeneric(\account\AccountSetting::EXCESS_AMORTIZATION_CHARGE_CLASS, $eFinancialYear);

			$this->assertEquals(NULL, $this->readCheck($eFinancialYear, 'excessOrphan'), $label.' : aucun solde avant l\'écriture');

			foreach($amounts as $amount) {
				$this->writeManual($eFinancialYear, '68725', '145', $amount, FALSE);
			}

			$this->assertEquals($orphan, $this->readCheck($eFinancialYear, 'excessOrphan')['amount'] ?? NULL, $label.' : le solde sans fiche');
			$this->assertEquals(200.0, $this->readCheck($eFinancialYear, 'excessMissing')['amount'] ?? NULL, $label.' : le dérogatoire à constater reste dit');

			$this->restart();

		}

		// Jamais clos, la clôture écrit le dérogatoire depuis la fiche : le même solde n'est pas celui qu'elle attend
		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, NULL);
		$this->addWithoutExcess($eFinancialYear, 'Herse');
		\account\AccountLib::getOrCreateFromGeneric(\account\AccountSetting::EXCESS_AMORTIZATION_CHARGE_CLASS, $eFinancialYear);
		$this->writeManual($eFinancialYear, '68725', '145', 200.0, FALSE);

		$this->assertEquals(200.0, $this->readCheck($eFinancialYear, 'excessOrphan')['amount'] ?? NULL, 'jamais clos : le solde sans fiche est signalé');

	}

	/** L'exercice suivant reçoit le 145 en à-nouveau, et sa première clôture le signale comme tout solde sans fiche. */
	public function testExpectedExcessTheYearAfter(): void {

		$eFinancialYear = $this->closeAndReopen('Pulvérisateur');
		$eAsset = $this->addWithoutExcess($eFinancialYear, 'Herse');
		\account\AccountLib::getOrCreateFromGeneric(\account\AccountSetting::EXCESS_AMORTIZATION_CHARGE_CLASS, $eFinancialYear);
		$this->writeManual($eFinancialYear, '68725', '145', 200.0, FALSE);

		[$action] = $this->runPage('doReclose', 'POST', ['id' => $eFinancialYear['id']]);

		$this->assertEquals(\RedirectAction::class, $action::class, 'l\'exercice se referme');

		$this->setClock('2028-02-01 10:00:00');

		FinancialYearLib::openFinancialYear($this->financialYearByYear('2027'), []);
		FinancialYearLib::deleteCache($this->eStructure);

		$eFinancialYearNext = $this->financialYearByYear('2027');

		$this->assertEquals(200.0, $this->readCheck($eFinancialYearNext, 'excessOrphan')['amount'] ?? NULL, 'l\'année suivante : le solde repris est signalé');
		$this->assertEquals(200.0, $this->readCheck($eFinancialYearNext, 'excessMissing')['amount'] ?? NULL, 'l\'année suivante : la fiche est encore à passer en dérogatoire');

		\asset\AssetLib::update(\asset\AssetLib::getById($eAsset['id']), ['isExcess']);

		$this->assertEquals(NULL, $this->readCheck($eFinancialYearNext, 'excessMissing'), 'fiche modifiée : plus rien à constater');
		$this->assertEquals(NULL, $this->readCheck($eFinancialYearNext, 'excessOrphan'), 'fiche modifiée : le solde n\'est plus signalé');

	}

	/** Lire la comptabilité sans la tenir, ou ne pas y avoir accès, n'ouvre ni l'écran ni aucun de ses gestes. */
	public function testRightsOnReopened(): void {

		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, '2027-01-20');
		$state = $this->readState($eFinancialYear);

		foreach([\structure\Role::LIMITED, \structure\Role::DENIED] as $accounting) {

			$this->connectAs($accounting);

			foreach(['close' => 'GET', 'reclose' => 'GET', 'doClose' => 'POST', 'doReclose' => 'POST'] as $page => $method) {

				[$action] = $this->runPage($page, $method, ['id' => $eFinancialYear['id']]);

				$this->assertEquals(\NotAllowedAction::class, $action::class, $accounting.', '.$page.' : refusé par le droit');

			}

			$this->assertEquals($state, $this->readState($eFinancialYear), $accounting.' : l\'exercice reste rouvert');

		}

		$this->connectAs(\structure\Role::FULL);

		[$action] = $this->runPage('close', 'GET', ['id' => $eFinancialYear['id']]);

		\structure\MemberLib::clearCache();

		$this->assertEquals(\ViewAction::class, $action::class, 'en accès complet, sans être administrateur : l\'écran s\'ouvre');

	}

	/**
	 * Le même enchaînement pour une dépréciation : saisie en plus, son point est levé, qu'il reste ou non une fiche à
	 * doter. Annulée puis ressaisie, celle de la clôture reste la seule au compte, et il n'y a rien à vérifier.
	 */
	public function testManualDepreciationAfterClosing(): void {

		foreach([FALSE, TRUE] as $isCancelled) {

			$label = $isCancelled ? 'annulée puis ressaisie' : 'saisie en plus';
			$eFinancialYear = $this->closeAndReopen('Serre '.$label, depreciation: 300.0);

			if($isCancelled) {
				$this->writeManual($eFinancialYear, '6816', '291', 300.0, TRUE);
			}

			$this->writeManual($eFinancialYear, '6816', '291', 300.0, FALSE);

			$check = $this->readCheck($eFinancialYear, 'manualDepreciation');

			$this->assertEquals($isCancelled, $check === NULL, $label.' : le point');

			if($check !== NULL) {
				$this->assertFalse(str_contains(FinancialYearUi::getCheckTitle($check, $eFinancialYear), 'à annuler'), $label.' : le titre ne la dit pas en double');
				$this->assertTrue(str_contains(FinancialYearUi::getCheckDetail($check, $eFinancialYear), 'Si celle du même bien a déjà été enregistrée à la clôture, supprimez'), $label.' : à supprimer si elle est en double');
			}

			$this->restart();

		}

	}

	/** La même règle pour une dépréciation, selon ce que ses fiches portent et qu'elle est à garder ou non. */
	public function testManualDepreciationOfReopenedYear(): void {

		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, TRUE, FinancialYear::OPEN, '2027-01-20');

		foreach([
			'seule' => [0, FALSE, FALSE, FALSE],
			'en face d\'une fiche' => [1, FALSE, TRUE, TRUE],
			'reprise, en face d\'une fiche' => [1, TRUE, TRUE, FALSE],
		] as $label => [$nDotation, $isKept, $isAnnounced, $isToDelete]) {

			$check = [
				'key' => 'manualDepreciation', 'status' => ClosingLib::STATUS_WATCH,
				'cOperation' => new \Collection([new \journal\Operation(['id' => 1])]),
				'isImported' => $isKept, 'isKept' => $isKept, 'nDotation' => $nDotation,
				'isDuplicate' => ($nDotation > 0 and $isKept === FALSE),
			];

			$detail = FinancialYearUi::getCheckDetail($check, $eFinancialYear);

			$this->assertFalse(str_contains(FinancialYearUi::getCheckTitle($check, $eFinancialYear), 'à annuler'), $label.' : le titre ne demande pas d\'annuler');
			$this->assertTrue(str_contains($detail, 'n\'empêche pas de refermer'), $label.' : elle n\'empêche pas de refermer');
			$this->assertEquals($isAnnounced, str_contains($detail, 'Aucune dépréciation ne sera enregistrée'), $label.' : la refermeture n\'en écrit pas');
			$this->assertEquals($isToDelete, str_contains($detail, 'supprimez'), $label.' : supprimer si elle est en double');

			foreach(['Ce que la clôture écrira', 'nouvelle écriture', 'aussi enregistrée'] as $announce) {
				$this->assertFalse(str_contains($detail, $announce), $label.' : sans « '.$announce.' »');
			}

		}

	}

	/** Les deux réels et le micro-BA tenus en comptabilité, puis le livre des recettes, chacun assujetti ou non. */
	private function eachTenue(\Closure $scenario): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenario) {

			$tenues = match($accountingMode) {
				FinancialYear::ACCOUNTING => [
					[FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL],
					[FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::ACCRUAL],
					[FinancialYear::MICRO_BA, FinancialYear::CASH],
				],
				FinancialYear::CASH_RECEIPTS => [
					[FinancialYear::MICRO_BA, FinancialYear::CASH],
				],
			};

			foreach($tenues as [$taxSystem, $accountingType]) {
				$scenario($accountingMode, $taxSystem, $accountingType, $hasVat, $accountingMode.', '.$taxSystem.($hasVat ? ', assujettie' : ', non assujettie'));
			}

		});

	}

	/**
	 * 2026 de F7 dans la tenue et l'état demandés. Sans build() ni les gestes du produit : la tenue d'un exercice qui
	 * porte des écritures ne se change pas par le formulaire, et le cas ne veut que l'état que laissent une clôture
	 * puis une réouverture, sans leurs écritures ni leurs archives.
	 */
	private function stage(string $accountingMode, string $taxSystem, string $accountingType, bool $hasVat, string $status, ?string $closeDate): FinancialYear {

		$eFinancialYear = $this->financialYearByYear('2026');

		FinancialYear::model()
			->whereId($eFinancialYear)
			->update([
				'accountingMode' => $accountingMode,
				'taxSystem' => $taxSystem,
				'accountingType' => $accountingType,
				'status' => $status,
				'closeDate' => $closeDate,
			]);

		// Sans build() : le cas pose l'assujettissement, que le formulaire de la configuration n'a pas à valider ici
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\ConfigurationLib::forget($this->eStructure);
		FinancialYearLib::deleteCache($this->eStructure);

		$eFinancialYear = FinancialYearLib::getById($eFinancialYear['id']);

		// Ce qu'une page charge en s'ouvrant (`StructureLib::load()`) : les textes des refus y lisent la tenue de l'exercice
		\structure\Structure::getConnected()['eFinancialYear'] = $eFinancialYear;

		return $eFinancialYear;
	}

	/** 2026 de F7 clôturé par `doClose` avec une fiche dotée de 1 000,00, puis rouvert. */
	private function closeAndReopen(string $description, ?float $depreciation = NULL, float $residualValue = 0.0): FinancialYear {

		$eFinancialYear = $this->stage(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL, FinancialYear::ACCRUAL, FALSE, FinancialYear::OPEN, NULL);

		$eAsset = \asset\AssetFixtureTest::asset($eFinancialYear, ['acquisitionVat' => FALSE, 'value' => 5000.0, 'residualValue' => $residualValue, 'description' => $description]);

		// La fiche d'avant que la résiduelle ouvre le dérogatoire, que AssetLib::create() y fait entrer depuis
		if($residualValue > 0.0) {
			\asset\Asset::model()->update($eAsset, ['isExcess' => FALSE]);
		}

		if($depreciation !== NULL) {

			$eDepreciation = new \asset\Depreciation([
				'asset' => $eAsset,
				'financialYear' => $eFinancialYear,
				'amount' => $depreciation,
				'way' => \asset\Depreciation::DOTATION,
				'type' => \asset\Depreciation::NORMAL,
			]);

			\asset\Depreciation::model()->insert($eDepreciation);

		}

		[$action] = $this->runPage('doClose', 'POST', ['id' => $eFinancialYear['id']]);

		$this->assertEquals([FinancialYear::CLOSE, '2027-02-01'], $this->readState($eFinancialYear), $description.' : la clôture passe, lu '.$action::class.' '.$this->getFail($action));
		$this->assertEquals([(5000.0 - $residualValue) / 5], array_map(floatval(...), \asset\Amortization::model()->select('amount')->whereAsset($eAsset)->getColumn('amount')), $description.' : la clôture dote la fiche');

		FinancialYearLib::reopen(FinancialYearLib::getById($eFinancialYear['id']));

		return FinancialYearLib::getById($eFinancialYear['id']);

	}

	/** Le rôle se pose sur le membre que MemberLib a mémoïsé : rien n'est écrit dans les rôles. */
	private function connectAs(string $accounting): void {

		\structure\MemberLib::clearCache();
		\structure\MemberLib::getOnline()[static::STRUCTURE]['role'] = new \structure\Role([
			'admin' => FALSE,
			'accounting' => $accounting,
			'accountingAnalyze' => FALSE,
			'selling' => FALSE,
			'planning' => \structure\Role::DENIED,
			'productionObserve' => FALSE,
			'productionAnalyze' => FALSE,
			'commercialisationAnalyze' => FALSE,
		]);

	}

	/** Une fiche avec une valeur résiduelle, hors dérogatoire comme avant que AssetLib::create() l'y fasse entrer. */
	private function addWithoutExcess(FinancialYear $eFinancialYear, string $description, array $input = []): \asset\Asset {

		$eAsset = \asset\AssetFixtureTest::asset($eFinancialYear, $input + ['acquisitionVat' => FALSE, 'value' => 5000.0, 'residualValue' => 1000.0, 'description' => $description]);

		// AssetLib::create() calcule aussi le solde d'une fiche reprise, que la fiche d'avant ne portait pas
		\asset\Asset::model()->update($eAsset, ['isExcess' => FALSE, 'excessAmortization' => 0.0, 'excessRecovery' => 0.0]);

		return $eAsset;

	}

	/** Rend la base et les mémoires au décor entre deux scénarios, qui clôturent chacun le même exercice. */
	private function restart(): void {

		$this->tearDown();
		$this->setUp();

	}

	/** Sans le geste du produit, qui la refuse : la dotation d'une clôture est numérotée. */
	private function eraseClosingAmortization(FinancialYear $eFinancialYear): void {

		$ids = \journal\OperationAsset::model()
			->select(['operation'])
			->join(\journal\Operation::model(), 'm1.operation = m2.id')
			->where('m1.mode', \journal\OperationAsset::AMORTIZATION)
			->where('m2.financialYear', $eFinancialYear['id'])
			->getColumn('operation')
			->getIds();

		\journal\OperationAsset::model()->whereOperation('IN', $ids)->delete();
		\journal\Operation::model()->whereId('IN', $ids)->delete();

	}

	private function writeManual(FinancialYear $eFinancialYear, string $charge, string $class, float $amount, bool $isReversed): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		[$chargeType, $classType] = $isReversed ? [\journal\Operation::CREDIT, \journal\Operation::DEBIT] : [\journal\Operation::DEBIT, \journal\Operation::CREDIT];

		$this->writeLine($eFinancialYear, $charge, $amount, $chargeType, $hash);
		$this->writeLine($eFinancialYear, $class, $amount, $classType, $hash);

	}

	/** Deux groupes d'une ligne, une charge et un produit du même montant : la balance de l'exercice reste équilibrée. */
	private function writeUnbalanced(FinancialYear $eFinancialYear, string $letter = \journal\JournalSetting::HASH_LETTER_WRITE): void {

		$this->writeLine($eFinancialYear, '616', 120.0, \journal\Operation::DEBIT, \journal\OperationLib::generateHash($letter));
		$this->writeLine($eFinancialYear, '7011', 120.0, \journal\Operation::CREDIT, \journal\OperationLib::generateHash($letter));

	}

	/** Sans la réouverture du produit, que 2026 clos refuserait : seul compte l'exercice précédent resté ouvert. */
	private function reopenPreviousYear(FinancialYear $eFinancialYear): void {

		$eFinancialYearPrevious = new FinancialYear($eFinancialYear->extracts(['accountingMode', 'accountingType', 'taxSystem', 'legalCategory', 'plan', 'vatSystem', 'vatFrequency']) + [
			'startDate' => '2025-01-01',
			'endDate' => '2025-12-31',
			'status' => FinancialYear::OPEN,
			'closeDate' => '2026-02-01 10:00:00',
		]);

		FinancialYear::model()->insert($eFinancialYearPrevious);
		FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Ce qu'une clôture ou une refermeture laisse derrière elle : écritures, dotations, journal des événements, archives. */
	private function countWritten(FinancialYear $eFinancialYear): array {

		return [
			\journal\Operation::model()->whereFinancialYear($eFinancialYear)->count(),
			\asset\Amortization::model()->whereFinancialYear($eFinancialYear)->count(),
			\securing\Log::model()->whereEvent('IN', [\securing\LogSetting::EVENT_FINANCIAL_YEAR_CLOSE, \securing\LogSetting::EVENT_FINANCIAL_YEAR_RECLOSE])->count(),
			Archive::model()->whereFinancialYear($eFinancialYear)->count(),
		];

	}

	/** La fiche que la personne crée depuis une ligne au compte d'immobilisation, sur cinq ans dès le premier jour de l'exercice. */
	private function createAssetFrom(FinancialYear $eFinancialYear, \journal\Operation $eOperation): \asset\Asset {

		\structure\Structure::getConnected()['eFinancialYear'] = $eFinancialYear;

		$eAsset = new \asset\Asset();
		$fw = new \FailWatch();

		$eAsset->build(\asset\AssetLib::getPropertiesCreate(), [
			'accountNumber' => $eOperation['accountNumber'],
			'accountLabel' => $eOperation['accountLabel'],
			'acquisitionDate' => $eFinancialYear['startDate'],
			'acquisitionVat' => FALSE,
			'value' => 800.0,
			'residualValue' => 0.0,
			'economicMode' => \asset\Asset::LINEAR,
			'fiscalMode' => \asset\Asset::LINEAR,
			'startDate' => $eFinancialYear['startDate'],
			'description' => 'Motopompe passée en charge',
			'economicDuration' => 60,
			'economicDurationScale' => 'month',
			'fiscalDuration' => 60,
			'fiscalDurationScale' => 'month',
			'isExcess' => FALSE,
			'economicAmortization' => 0.0,
		]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('fiche refusée : '.json_encode($fw->get())));

		$eAsset['createdBy'] = \user\ConnectionLib::getOnline();

		\asset\AssetLib::createFrom($eAsset, $eOperation, new \asset\Asset());

		return $eAsset;

	}

	private function writeLine(FinancialYear $eFinancialYear, string $class, float $amount, string $type, string $hash, ?string $date = NULL): void {

		\journal\OperationLib::createFromValues([
			'vatRule' => NULL,
			'financialYear' => $eFinancialYear['id'],
			'accountNumber' => $class,
			'accountLabel' => \account\AccountLabelLib::pad($class),
			'date' => $date ?? $eFinancialYear['endDate'],
			'description' => 'Saisie sans fiche',
			'amount' => $amount,
			'type' => $type,
			'hash' => $hash,
		]);

	}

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

	/** La cause que l'écart d'amortissement donne au compte 215, ou rien quand les fiches et le compte concordent. */
	private function assertGap(FinancialYear $eFinancialYear, ?string $origin, string $label): void {

		$check = $this->readCheck($eFinancialYear, 'assetAmortization');

		$this->assertEquals($origin === NULL ? ClosingLib::STATUS_OK : ClosingLib::STATUS_WATCH, $check['status'], $label.' : l\'écart d\'amortissement');

		if($origin === NULL) {
			return;
		}

		$isDuplicate = str_starts_with($origin, 'dotation en double');
		$detail = FinancialYearUi::getCheckDetail($check, $eFinancialYear);

		$this->assertEquals(substr_count($detail, '<p'), substr_count($detail, '</p>'), $label.' : chaque paragraphe ferme le précédent');
		$this->assertTrue(str_contains($this->renderCheck($eFinancialYear, $check), '('.$origin.')'), $label.' : la cause de l\'écart est « '.$origin.' »');
		$this->assertEquals($isDuplicate, str_contains($detail, 'dotation du montant de l\'écart'), $label.' : les deux cas sont donnés sur l\'écart exact');
		$isManual = ($origin === 'dotation saisie à la main');
		$this->assertEquals($isManual, str_contains($detail, 'saisie à la main. Elle n\'est rattachée à aucune fiche') or str_contains($detail, 'saisies à la main. Elles ne sont rattachées à aucune fiche'), $label.' : l\'écart vient des dotations saisies');
		$this->assertEquals($isDuplicate === FALSE and $isManual === FALSE, str_contains($detail, 'd\'un bien sorti pendant l\'exercice'), $label.' : le conseil habituel sur un autre montant');

	}

	/** La liste sous le texte du point : les comptes en écart, les fiches concernées. */
	private function renderCheck(FinancialYear $eFinancialYear, array $check): string {

		return new \ReflectionMethod(FinancialYearUi::class, 'closeCheckDetail')->invoke(new FinancialYearUi(), $this->eStructure, $eFinancialYear, $check);

	}

	private function readCheck(FinancialYear $eFinancialYear, string $key): ?array {
		return array_column(ClosingLib::getChecks($this->eStructure, $eFinancialYear, ClosingLib::getChecksData($this->eStructure, $eFinancialYear)), NULL, 'key')[$key] ?? NULL;
	}

	private function readState(FinancialYear $eFinancialYear): array {

		$eFinancialYear = FinancialYear::model()
			->select(['status', 'closeDate'])
			->whereId($eFinancialYear)
			->get();

		return [$eFinancialYear['status'], substr($eFinancialYear['closeDate'] ?? '', 0, 10)];

	}

	/** L'écran poste-t-il la clôture, la refermeture ? Lu sur l'adresse de ses formulaires. */
	private function getGestures(string $html): array {
		return [preg_match('#/financialYear/:doClose["?]#', $html) === 1, preg_match('#/financialYear/:doReclose["?]#', $html) === 1];
	}

	private function getUrl(\Action $action): string {
		return new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action);
	}

	private function getFail(\Action $action): ?string {
		return ($action instanceof \FailAction) ? new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action) : NULL;
	}

	/** La phrase que la personne lit : NULL quand le nom du refus ne mène à aucun texte, et l'écran n'affiche alors rien. */
	private function getMessage(\Action $action): ?string {
		return ($action instanceof \FailAction) ? ($action->getFailWatch()->format()[0][1] ?? NULL) : NULL;
	}

	private function render(\stdClass $data, string $accountingMode, ?string $view = NULL): string {

		$view = $this->getView('financialYear/index', $view ?? (($accountingMode === FinancialYear::CASH_RECEIPTS) ? 'closeCashReceipts' : 'close'));

		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		$level = ob_get_level();
		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {

			$body = '';

			while(ob_get_level() > $level) {
				$body = ob_get_clean().$body;
			}

		}

		return $body;

	}

	/** Un administrateur en poste de la structure de référence : isRole() lui ouvre tous les rôles. */
	private function getAdministrator(): \user\User {

		$eMember = \structure\Member::model()
			->select(['user' => \user\User::getSelection()])
			->join(\structure\Role::model(), 'm1.role = m2.id AND m2.admin = 1')
			->where('m1.structure', $this->eStructure['id'])
			->where('m1.status', \structure\Member::IN)
			->sort(['m1.id' => SORT_ASC])
			->get();

		if($eMember->empty()) {
			throw new \Exception('Aucun administrateur en poste sur la structure de référence #'.static::STRUCTURE);
		}

		return $eMember['user'];

	}

	/** @return array{0: \Action, 1: \stdClass} Ce que la page a levé, et la donnée qu'elle a préparée */
	private function runPage(string $action, string $method, array $input): array {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, $method);

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];

		$input = array_map(strval(...), $input);

		// StructureLib::load() lit REQUEST('structure'), une écriture lit POST() et une lecture GET()
		[$_GET, $_POST, $_REQUEST] = [
			($method === 'GET') ? $input : [],
			($method === 'POST') ? $input : [],
			$input + ['structure' => (string)static::STRUCTURE],
		];

		$data = new \stdClass();

		ob_start();

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'financialYear/index:'.$action), $data);
		} catch(\Action $result) {
			return [$result, $data];
		} finally {
			ob_end_clean();
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
		}

		throw new \Exception('financialYear/index:'.$action.' n\'a levé aucune action');

	}

}
?>
