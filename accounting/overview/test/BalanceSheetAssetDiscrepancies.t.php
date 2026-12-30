<?php
namespace overview;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Quand les fiches d'immobilisation et les écritures diffèrent (`AssetLib::getBrutDiscrepancies()`), le bilan nomme
 * chaque compte et mène au geste qui convient au sens de l'écart : créer la fiche qui manque, ou enregistrer l'écriture
 * et voir les immobilisations quand c'est l'écriture qui manque. Des écarts qui se compensent sont un même bien sur deux
 * comptes : proposer d'y créer une fiche ferait un doublon. Un compte sans fiche nomme les achats auxquels elle manque,
 * chacun avec les gestes de son écriture. Quand leur montant ne le prouve pas, il mène à celles de ses écritures qui
 * attendent une fiche et au formulaire, qui ne propose que ses sous-comptes. Un compte dont l'écriture manque nomme de même
 * les fiches absentes du bilan. Chaque geste est sur la ligne de son compte, de son achat ou de sa fiche.
 * Une avance n'attend aucune fiche avant la livraison : elle n'est pas montrée. Le classement lui-même est éprouvé par
 * `BrutReconciliation::testGroups()`, et les biens reconnus sur deux comptes par `BrutReconciliation::testOtherAccount()`.
 *
 * Un exercice clos ne reçoit plus d'écriture : ce qui en passe une mène à l'exercice ouvert.
 *
 * Le bilan est aussi ouvert à qui consulte la comptabilité, et à qui n'en a que l'analyse : aucun lien n'y mène à un
 * écran refusé, celui des écritures sans tiers compris.
 *
 * La page est jouée puis sa vue rendue, sans le gabarit, et seuls s'y lisent les comptes nommés et l'adresse de chaque
 * bouton des encarts. Le livre des recettes n'a pas de bilan, et la TVA n'entre pas dans le rapprochement : les quatre
 * régimes ne se jouent pas.
 *
 * Décor : F5, où le tracteur de 12 000 € est écrit en 2154 en 2025, exercice clos, et repris par l'à-nouveau de 2026,
 * exercice ouvert, sans aucune fiche. Chaque cas pose les fiches qui le distinguent.
 *
 * Lancement : dev/test package=overview file=BalanceSheetAssetDiscrepancies
 */
class BalanceSheetAssetDiscrepanciesTest extends \asset\AssetFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	const EMAIL = 'decor.f5.admin@example.org';

	const CREATE = '/asset/:create';
	const REGISTER = '/immobilisations?tab=asset';
	const REGISTER_IN_PROGRESS = '/immobilisations?tab=inProgress';
	const JOURNAL = '/journal/livre-journal?accountLabel=';
	const ENTRY = '/journal/operation/';
	const ATTACH = '/asset/:attach';
	const OPERATION = '/journal/operation:create';
	const CLOSE = '/financialYear/:close';
	const THIRD_PARTY = '/journal/livre-journal?accountLabel=40100131&hash=';

	/** Une ligne d'encart, celle d'un compte, d'un achat ou d'une fiche. */
	const ROWS = '//div[starts-with(@class, "util-block-")]//div[contains(concat(" ", @class, " "), " util-row ")]';

	/** Le montant est au bilan, la fiche manque : l'achat de 2025 est nommé, sur l'exercice clos comme sur l'exercice ouvert, qui n'en a que l'à-nouveau. */
	public function testEntryWithoutAsset(): void {

		foreach(['2025', '2026'] as $year) {

			if($this->requireNoAsset() === FALSE) {
				return;
			}

			$this->assertScreen(['215'], [...self::getPurchase('21540000', 12000.0)], $year, 'écriture sans fiche, '.$year);

		}

	}

	/** La fiche est au registre, son montant manque au bilan : aucune fiche n'est à créer. */
	public function testAssetWithoutEntry(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		$eFinancialYear = $this->financialYearByYear('2026');

		self::asset($eFinancialYear, ['value' => 12000.0]);
		$this->assertScreen([], [], '2026', 'fiche et écriture concordent');

		self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 1200.0]);
		$this->assertScreen(['213'], [self::OPERATION, self::REGISTER, self::getAssetLink('21310000', 1200.0)], '2026', 'fiche sans écriture', books: []);

		self::asset($eFinancialYear, ['value' => 3000.0]);
		$this->assertScreen(['213', '215'], [self::OPERATION, self::REGISTER, self::getAssetLink('21310000', 1200.0), self::getAssetLink('21540000', 3000.0)], '2026', 'le grand livre d\'un compte sans écriture est vide', books: ['215']);

	}

	/** L'exercice clos nomme l'écart, l'écriture va dans l'exercice ouvert (`assertScreen()` lit l'exercice de l'adresse). */
	public function testAssetWithoutEntryInAClosedYear(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		self::asset($this->financialYearByYear('2025'), ['value' => 13000.0], enteredBeforeResumeRule: TRUE);
		$this->assertScreen(['215'], [self::OPERATION, self::REGISTER], '2025', 'fiche sans écriture, exercice clos');

	}

	/** L'écriture qui manquait à l'exercice clos est dans l'exercice ouvert : ni l'un ni l'autre ne demande plus rien. */
	public function testSettledInTheOpenYear(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		$building = ['accountNumber' => '213', 'accountLabel' => '21310000'];

		self::asset($this->financialYearByYear('2025'), ['value' => 12000.0], enteredBeforeResumeRule: TRUE);
		self::asset($this->financialYearByYear('2025'), ['value' => 1200.0] + $building, enteredBeforeResumeRule: TRUE);
		$this->assertScreen(['213'], [self::OPERATION, self::REGISTER, self::getAssetLink('21310000', 1200.0)], '2025', 'aucune écriture', books: []);

		$this->write('2026', '213', '21310000', \journal\Operation::DEBIT, 1200.0);
		$this->assertScreen([], [], '2025', 'l\'écriture enregistrée dans l\'exercice ouvert');
		$this->assertScreen([], [], '2026', 'l\'exercice ouvert a son écriture');

	}

	/**
	 * Tant que l'exercice d'avant est ouvert, ses biens manquent à celui qui suit : l'encart mène à sa clôture, et d'abord à
	 * celle du plus ancien quand plusieurs attendent la leur. Un à-nouveau enregistré à la main serait repris une seconde
	 * fois à l'ouverture. Un livre des recettes n'a pas de bilan à reprendre.
	 */
	public function testPreviousYearStillOpen(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		$eFinancialYear = $this->financialYearByYear('2026');
		self::asset($eFinancialYear, ['value' => 12000.0]);
		self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 1200.0]);

		$eFinancialYearFirst = $this->createFirstFinancialYear();

		$getClose = fn(\financialYear\FinancialYear $eFinancialYear) => self::CLOSE.'?structure='.self::STRUCTURE.'&id='.$eFinancialYear['id'];
		$getSee = fn(\financialYear\FinancialYear $eFinancialYear) => \structure\StructureUi::urlFinancialYear($eFinancialYear, $this->eStructure).'/etats-financiers/';

		$open = ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL, 'hasOpeningBalance' => TRUE];
		$closed = ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2026-01-15', 'hasOpeningBalance' => TRUE];
		$unopened = ['hasOpeningBalance' => FALSE];

		foreach([
			'2025 ouvert, 2026 sans à-nouveaux' => [$closed, $open, FALSE, $getClose($this->financialYearByYear('2025')), 0, 'l\'exercice 2025. Les biens de son bilan'],
			'2025 ouvert, à ouvrir lui-même' => [$closed, $unopened + $open, FALSE, $getSee($this->financialYearByYear('2025')), 0, 'l\'exercice 2025. Les biens de son bilan'],
			'2024 et 2025 ouverts' => [$unopened + $open, $unopened + $open, FALSE, $getClose($eFinancialYearFirst), 0, 'l\'exercice 2024, puis les suivants. Les biens de leurs bilans'],
			'2025 ouvert, 2026 avec ses à-nouveaux' => [$closed, $open, TRUE, self::OPERATION, 0, NULL],
			'2025 clos, 2026 sans à-nouveaux' => [$open, $closed, FALSE, self::OPERATION, 1, NULL],
			'2025 au livre des recettes' => [$closed, ['accountingMode' => \financialYear\FinancialYear::CASH_RECEIPTS] + $open, FALSE, self::OPERATION, 1, NULL],
		] as $label => [$valuesFirst, $values, $hasOpeningBalance, $gesture, $openings, $toClose]) {

			// Sans build() : la clôture et l'ouverture passent par leurs écrans, dont le cas ne lit que l'état des exercices
			\financialYear\FinancialYear::model()->update($eFinancialYearFirst, $valuesFirst);
			\financialYear\FinancialYear::model()->update($this->financialYearByYear('2025'), $values);
			\financialYear\FinancialYear::model()->update($eFinancialYear, ['hasOpeningBalance' => $hasOpeningBalance]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->assertScreen(['213'], [$gesture, self::REGISTER, self::getAssetLink('21310000', 1200.0)], '2026', $label, books: []);

			$html = $this->renderBalanceSheet($this->getInput('2026'), $label);

			$this->assertEquals($openings, substr_count($html, 'enregistrez son à-nouveau'), $label.' : l\'à-nouveau à enregistrer à la main');
			$this->assertEquals($toClose === NULL ? 0 : 1, substr_count($html, $toClose ?? 'Clôturez d\'abord'), $label.' : l\'exercice à clôturer d\'abord');

		}

	}

	/** Un exercice 2024, que F5 n'a pas. */
	private function createFirstFinancialYear(): \financialYear\FinancialYear {

		$eFinancialYear = new \financialYear\FinancialYear(
			['startDate' => '2024-01-01', 'endDate' => '2024-12-31', 'createdBy' => $this->getReader()]
			+ $this->financialYearByYear('2025')->extracts(['status', 'accountingType', 'accountingMode', 'taxSystem', 'plan', 'legalCategory'])
		);

		// Sans build() : il vérifierait les dates d'un exercice créé à l'écran, et seul compte ici qu'il précède 2025
		\financialYear\FinancialYear::model()->insert($eFinancialYear);

		return $eFinancialYear;

	}

	/** Deux comptes sans fiche : chacun a ses propres gestes. */
	public function testTwoAccountsWithoutAsset(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		$this->write('2026', '213', '21310000', \journal\Operation::DEBIT, 1200.0);

		$this->assertScreen(['213', '215'], [...self::getPurchase('21310000', 1200.0), ...self::getPurchase('21540000', 12000.0)], '2026', 'deux comptes sans fiche');

	}

	/**
	 * Un achat n'est nommé que si son montant prouve que sa fiche manque. Une fiche saisie sans écriture n'est rattachée à aucun
	 * achat : nommer celui qu'elle représente en ferait créer une seconde.
	 */
	public function testPurchases(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		$eFinancialYear = $this->financialYearByYear('2026');

		$this->write('2026', '213', '21310000', \journal\Operation::DEBIT, 1200.0);
		$this->write('2026', '213', '21350000', \journal\Operation::DEBIT, 300.0);
		$this->assertScreen(
			['213', '215'],
			[...self::getPurchase('21310000', 1200.0), ...self::getPurchase('21350000', 300.0), ...self::getPurchase('21540000', 12000.0)],
			'2026', 'deux achats sur un compte'
		);

		$this->write('2026', '2154', '21540000', \journal\Operation::DEBIT, 12000.0);
		$this->assertScreen(['215'], [...self::getPurchase('21540000', 12000.0)], '2025', 'un achat du même montant fait après l\'exercice');

		self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 1200.0]);
		self::asset($eFinancialYear, ['value' => 12000.0]);
		$this->assertScreen(
			['213', '215'],
			[...self::getPurchase('21350000', 300.0), self::getEntries('215', 2), self::CREATE.' 215'],
			'2026', 'une fiche sans écriture du montant d\'un achat, puis de celui de deux achats'
		);

		self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 200.0]);
		$this->assertScreen(['213', '215'], [self::getEntries('213', 2), self::CREATE.' 213', self::getEntries('215', 2), self::CREATE.' 215'], '2026', 'une fiche qui n\'a le montant d\'aucun achat');

	}

	/** Seul le montant qui n'a pas encore de fiche compte, et un avoir n'est pas un achat. */
	public function testPurchaseWithAsset(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		$eFinancialYear = $this->financialYearByYear('2026');

		self::asset($eFinancialYear, ['value' => 12000.0]);

		foreach([800.0, 300.0] as $value) {

			// Sans build() : il vérifierait le formulaire de rattachement, et seul compte ici le lien écrit
			$eOperationAsset = new \journal\OperationAsset([
				'operation' => $this->write('2026', '2154', '21540000', \journal\Operation::DEBIT, 800.0),
				'asset' => self::asset($eFinancialYear, ['value' => $value]),
				'mode' => \journal\OperationAsset::MATCH,
				'amount' => $value,
			]);

			\journal\OperationAsset::model()->insert($eOperationAsset);

		}

		$this->assertScreen(['215'], self::getPurchase('21540000', 500.0, isAttachable: TRUE), '2026', 'un achat qui a sa fiche, un autre qui ne l\'a qu\'en partie, et une fiche du compte qui peut le recevoir');

		$this->write('2026', '2154', '21540000', \journal\Operation::CREDIT, 100.0);
		$this->assertScreen(['215'], [self::getEntries('215', 3), self::CREATE.' 215'], '2026', 'un avoir : les deux achats qui n\'ont pas toute leur fiche, et lui');

	}

	/** Une longue liste ne montre que ses premiers achats, et mène aux écritures pour les autres. */
	public function testManyPurchases(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		self::asset($this->financialYearByYear('2026'), ['value' => 12000.0]);

		$purchases = [];

		for($position = 1; $position <= BalanceSheetUi::DISCREPANCIES_SHOWN + 2; $position++) {

			$this->write('2026', '213', '21310000', \journal\Operation::DEBIT, 100.0 + $position);

			// Un seul achat de plus prend la ligne qui l'aurait compté
			if($position === BalanceSheetUi::DISCREPANCIES_SHOWN + 1) {
				$this->assertScreen(['213'], array_merge($purchases, self::getPurchase('21310000', 100.0 + $position)), '2026', 'une liste entière');
			}

			if($position <= BalanceSheetUi::DISCREPANCIES_SHOWN) {
				$purchases = array_merge($purchases, self::getPurchase('21310000', 100.0 + $position));
			}

		}

		$this->assertScreen(['213'], [...$purchases, self::getEntries('213', BalanceSheetUi::DISCREPANCIES_SHOWN + 2)], '2026', 'deux achats de plus');

	}

	/** Une fiche n'est nommée que si son montant prouve qu'elle manque au bilan : nommer la mauvaise ferait supprimer un bien qui y est. */
	public function testMissingAssets(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		$eFinancialYear = $this->financialYearByYear('2026');
		$building = ['accountNumber' => '213', 'accountLabel' => '21310000'];
		$gestures = [self::OPERATION, self::REGISTER];

		self::asset($eFinancialYear, ['value' => 12000.0]);
		self::asset($eFinancialYear, ['value' => 1200.0] + $building);
		self::asset($eFinancialYear, ['value' => 300.0] + $building);
		$this->assertScreen(['213'], [...$gestures, self::getAssetLink('21310000', 1200.0), self::getAssetLink('21310000', 300.0)], '2026', 'deux fiches sans écriture', books: []);

		$this->write('2026', '213', '21310000', \journal\Operation::DEBIT, 1200.0);
		$this->assertScreen(['213'], [...$gestures, self::getAssetLink('21310000', 300.0)], '2026', 'une seule fiche a le montant qui manque');

		$this->write('2026', '213', '21310000', \journal\Operation::DEBIT, 100.0);
		$this->assertScreen(['213'], $gestures, '2026', 'aucune fiche n\'a le montant qui manque');

		self::asset($eFinancialYear, ['value' => 100.0] + $building);
		self::asset($eFinancialYear, ['value' => 100.0] + $building);
		$this->write('2026', '213', '21310000', \journal\Operation::DEBIT, 300.0);
		$this->assertScreen(['213'], $gestures, '2026', 'deux fiches ont le montant qui manque');

	}

	/** Une longue liste ne montre que ses premières fiches, et dit combien il en reste. */
	public function testManyMissingAssets(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		$eFinancialYear = $this->financialYearByYear('2026');
		self::asset($eFinancialYear, ['value' => 12000.0]);

		$links = [self::OPERATION, self::REGISTER];

		for($position = 1; $position <= BalanceSheetUi::DISCREPANCIES_SHOWN + 2; $position++) {

			self::asset($eFinancialYear, ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 100.0 + $position]);

			if($position <= BalanceSheetUi::DISCREPANCIES_SHOWN) {
				$links[] = self::getAssetLink('21310000', 100.0 + $position);
			}

			if($position === BalanceSheetUi::DISCREPANCIES_SHOWN + 1) {
				$this->assertScreen(['213'], [...$links, self::getAssetLink('21310000', 100.0 + $position)], '2026', 'une liste entière', books: [], others: 0);
			}

		}

		$this->assertScreen(['213'], $links, '2026', 'deux fiches de plus', books: [], others: 2);

	}

	/** Chaque consigne n'est donnée que lorsqu'une ligne porte son geste. */
	public function testAnnouncedCreation(): void {

		$getOperation = function(string $type, float $amount, bool $isAttachable): \journal\Operation {

			$eOperation = \journal\OperationLib::getByIdWithElements($this->write('2026', '205', '20500000', $type, $amount)['id']);
			$eOperation['isAttachable'] = $isAttachable;

			return $eOperation;

		};

		$count = function(array $groups): array {

			$html = $this->read(fn() => new BalanceSheetUi()->getAssetDiscrepancies($this->eStructure, $this->financialYearByYear('2026'), $this->financialYearByYear('2026'), $groups, new \Collection()));

			return array_map(fn(string $searched) => substr_count($html, $searched), [
				'depuis les écritures' => 'Partez de l\'écriture de son achat', 'lien des écritures' => '&financialYearReset', 'fiche sans écriture' => '&classPrefix=',
				'rattacher un achat' => 'rattachez-le à cette fiche', 'rattacher un avoir' => 'Rattachez ensuite chaque avoir', 'lien du rattachement' => self::ATTACH,
			]);

		};

		$eOperation = $getOperation(\journal\Operation::DEBIT, 700.0, FALSE);
		$eOperationAttachable = $getOperation(\journal\Operation::DEBIT, 700.0, TRUE);

		foreach([FALSE, TRUE] as $isEitherWay) {
			foreach([
				'aucun achat trouvé' => [new \Collection(), ['zzA', 'zzB'], [2, 2, 2, 0, 0, 0]],
				'aucune écriture' => [new \Collection(), [], [0, 0, 2, 0, 0, 0]],
				'un achat trouvé' => [new \Collection([$eOperation]), ['zzA'], [0, 0, 0, 0, 0, 0]],
				'un achat trouvé, qu\'une fiche peut recevoir' => [new \Collection([$eOperationAttachable]), ['zzA'], [0, 0, 0, 2, 0, 2]],
			] as $label => [$cOperation, $hashes, $expected]) {

				$groups = $this->getGroups(TRUE, FALSE, $cOperation, $hashes);

				if($isEitherWay === FALSE) {
					$groups['withoutOperation'] = [];
				}

				$this->assertEquals($expected, array_values($count($groups)), $label.($isEitherWay ? ', des écarts des deux sens' : '').' : les consignes et leurs gestes, en cours comprise');

			}
		}

		// Un avoir derrière une longue liste n'est pas à l'écran : la consigne attend qu'il y soit
		$eOperationCredit = $getOperation(\journal\Operation::CREDIT, 100.0, TRUE);

		foreach([1 => 2, BalanceSheetUi::DISCREPANCIES_SHOWN => 2, BalanceSheetUi::DISCREPANCIES_SHOWN + 1 => 0] as $purchases => $expected) {

			$cOperationListed = new \Collection([...array_fill(0, $purchases, $eOperation), $eOperationCredit]);

			$this->assertEquals([$expected, $expected], array_values(array_intersect_key($count($this->getGroups(TRUE, FALSE, $cOperationListed, ['zzA'])), ['rattacher un avoir' => 1, 'lien du rattachement' => 1])), $purchases.' achat(s) avant un avoir');

		}

		// Un compte dont l'achat est trouvé à côté d'un compte sans achat : la consigne vaut pour les deux
		$groups = $this->getGroups(TRUE, FALSE, new \Collection([$eOperation]), ['zzA']);
		$groups['withoutAsset']['207'] = ['cOperation' => new \Collection()] + $groups['withoutAsset']['205'];

		$this->assertEquals([1, 1, 1, 0, 0, 0], array_values($count($groups)), 'un achat trouvé sur deux comptes : la fiche sans écriture est annoncée et proposée');

	}

	/** Le formulaire ouvert depuis la ligne d'un compte ne propose que ses sous-comptes, et une valeur qui n'est pas une immobilisation ne le borne pas. */
	public function testCreateFromAccount(): void {

		$every = [\account\AccountSetting::ASSET_GENERAL_CLASS, \account\AccountSetting::GRANT_ASSET_CLASS];

		foreach(['215' => ['215'], '231' => ['231'], '' => $every, '281' => $every, '445' => $every] as $classPrefix => $expected) {

			$input = ['structure' => self::STRUCTURE] + ($classPrefix === '' ? [] : ['classPrefix' => (string)$classPrefix]);
			$thrown = $this->replayPage('asset/index', 'create', 'GET', $this->getReader(), $input);

			if($this->assertTrue($thrown instanceof \ViewAction, 'le formulaire s\'ouvre ('.$this->describeThrown($thrown).')') === FALSE) {
				return;
			}

			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
			$view = $this->getView('asset/index', 'create');
			$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);

			$panel = $this->read(fn() => new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template));

			$document = new \DOMDocument();
			$document->loadHTML('<?xml encoding="utf-8"?>'.new \ReflectionProperty(\Panel::class, 'body')->getValue($panel), LIBXML_NOERROR);

			$bodies = [];

			foreach(new \DOMXPath($document)->query('//*[@data-account-number]/@data-autocomplete-body') as $node) {
				$bodies[] = json_decode($node->value, TRUE)['classPrefixes'] ?? NULL;
			}

			$this->assertEquals([$expected], $bodies, 'comptes proposés depuis « '.$classPrefix.' »');

			// Sa date d'acquisition est celle de sa mise en service
			$this->assertEquals(
				(string)$classPrefix === '231' ? 0 : 1,
				new \DOMXPath($document)->query('//input[@name="acquisitionDate"]')->length,
				'date d\'acquisition demandée depuis « '.$classPrefix.' »'
			);

		}

	}

	/** Les immobilisations en cours ont leur onglet, où mène le lien quand elles sont seules en écart. */
	public function testInProgressWithoutEntry(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		self::asset($this->financialYearByYear('2026'), ['value' => 12000.0]);

		if($this->createInProgress() === FALSE) {
			return;
		}

		$this->assertScreen(['231'], [self::OPERATION, self::REGISTER_IN_PROGRESS, self::getAssetLink('23130000', 5000.0)], '2026', 'immobilisation en cours sans écriture', books: []);

		self::asset($this->financialYearByYear('2026'), ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 1200.0]);
		$this->assertScreen(['213', '231'], [self::OPERATION, self::REGISTER, self::getAssetLink('21310000', 1200.0), self::getAssetLink('23130000', 5000.0)], '2026', 'avec une autre immobilisation, le registre', books: []);

	}

	/** L'écriture d'une immobilisation en cours n'a pas de fiche : le geste part de l'achat, comme pour un autre bien. */
	public function testInProgressWithoutAsset(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		$this->write('2026', '2313', '23130000', \journal\Operation::DEBIT, 5000.0);
		$this->assertScreen(['215', '231'], [...self::getPurchase('21540000', 12000.0), ...self::getPurchase('23130000', 5000.0)], '2026', 'avec une autre immobilisation sans fiche');

		self::asset($this->financialYearByYear('2026'), ['value' => 12000.0]);
		$this->assertScreen(['231'], self::getPurchase('23130000', 5000.0), '2026', 'immobilisation en cours sans fiche');

		$this->write('2026', '2341', '23410000', \journal\Operation::DEBIT, 700.0);
		$this->write('2026', '2341', '23410000', \journal\Operation::CREDIT, 100.0);
		$this->assertScreen(['231', '234'], [...self::getPurchase('23130000', 5000.0), ...self::getPurchase('23410000', 700.0), self::getEntryLink('23410000', 100.0)], '2026', 'un avoir sur le second compte');

	}

	/** Un bien en cours dont l'achat n'est pas retrouvé : la fiche créée sans écriture, comme le propose la ligne de son compte, lève l'écart. */
	public function testInProgressCreatedWithoutOperation(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		self::asset($this->financialYearByYear('2026'), ['value' => 12000.0]);
		$this->write('2026', '2313', '23130000', \journal\Operation::DEBIT, 5000.0);
		$this->assertScreen(['231'], self::getPurchase('23130000', 5000.0), '2026', 'avant la fiche');

		if($this->createInProgress() === FALSE) {
			return;
		}

		$this->assertScreen([], [], '2026', 'après la fiche');

	}

	/** La fiche d'un hangar de 5 000 € en construction, postée comme le formulaire l'envoie, sans écriture ni date d'acquisition. */
	private function createInProgress(): bool {

		$thrown = $this->replayPage('asset/index', 'doCreate', 'POST', $this->getReader(), [
			'structure' => self::STRUCTURE,
			'description' => 'Hangar en construction',
			'accountNumber' => '2313',
			'accountLabel' => '23130000',
			'value' => '5000',
			'acquisitionVat' => '',
		]);

		return (
			$this->assertTrue($thrown instanceof \ReloadAction, 'la fiche en cours est créée ('.$this->describeThrown($thrown).')') and
			$this->assertEquals([\asset\Asset::WAITING], \asset\Asset::model()->whereAccountLabel('23130000')->getColumn('status'), 'elle attend sa mise en service')
		);

	}

	/** Une avance n'est pas un bien : rien n'est à faire avant la livraison, et l'écran n'en dit rien. */
	public function testAdvance(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		self::asset($this->financialYearByYear('2026'), ['value' => 12000.0]);

		$this->write('2026', '238', '23800000', \journal\Operation::DEBIT, 900.0);
		$this->assertScreen([], [], '2026', 'avance seule');

		$this->write('2026', '2313', '23130000', \journal\Operation::DEBIT, 5000.0);
		$this->assertScreen(['231'], self::getPurchase('23130000', 5000.0), '2026', 'à côté d\'une immobilisation en cours');

	}

	/** La fiche est en 2181 et l'écriture en 2154, à côté d'une fiche sans écriture du même compte : le bien est reconnu, et n'est demandé ni d'un côté ni de l'autre. */
	public function testOtherAccountBesideTheSameAccount(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		$eOperation = \journal\Operation::model()
			->select(['id', 'date'])
			->whereAccountLabel('21540000')
			->whereIsOpening(FALSE)
			->get();

		$vehicle = ['accountNumber' => '218', 'accountLabel' => '21810000'];

		self::asset($this->financialYearByYear('2025'), ['value' => 12000.0, 'acquisitionDate' => $eOperation['date'], 'startDate' => $eOperation['date']] + $vehicle, enteredBeforeResumeRule: TRUE);
		self::asset($this->financialYearByYear('2026'), ['value' => 700.0] + $vehicle);

		$this->assertScreen(
			['218', '215', '218'],
			[self::OPERATION, self::REGISTER, self::getAssetLink('21810000', 700.0), self::OPERATION, self::REGISTER, self::getAssetLink('21810000', 12000.0), self::getEntryLink('21540000', 12000.0)],
			'2026', 'un bien sur deux comptes, et une fiche sans écriture sur l\'un d\'eux', books: ['215']
		);

	}

	/** Le tracteur est en 2181 au registre : un troisième compte en écart ne fait pas demander sa fiche une seconde fois. */
	public function testOtherAccountBesideAnotherDiscrepancy(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		self::asset($this->financialYearByYear('2026'), ['accountNumber' => '218', 'accountLabel' => '21810000', 'value' => 12000.0]);
		self::asset($this->financialYearByYear('2026'), ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 1200.0]);

		$this->assertScreen(
			['213', '215', '218'],
			[self::OPERATION, self::REGISTER, self::getAssetLink('21310000', 1200.0), self::OPERATION, self::REGISTER, self::getAssetLink('21810000', 12000.0)],
			'2026', 'un bien sur deux comptes, et une fiche sans écriture', books: ['215']
		);

	}

	/** Le même bien en 2181 au registre et en 2154 dans les écritures : rien ne manque, et aucune fiche n'est à créer. */
	public function testSameTotalOnOtherAccounts(): void {

		foreach([
			'au centime' => [12000.0, ['215', '218'], [self::OPERATION, self::REGISTER]],
			'à un euro près' => [11999.0, ['215', '218'], [self::OPERATION, self::REGISTER]],
			'à plus d\'un euro' => [11998.99, ['218', '215'], [...self::getPurchase('21540000', 12000.0), self::OPERATION, self::REGISTER]],
		] as $name => [$value, $accounts, $links]) {

			if($this->requireNoAsset() === FALSE) {
				return;
			}

			$eAsset = self::asset($this->financialYearByYear('2026'), ['accountNumber' => '218', 'accountLabel' => '21810000', 'value' => $value]);

			$this->assertScreen($accounts, [...$links, self::getAssetLink('21810000', $value)], '2026', 'montants sur deux comptes, '.$name, books: ['215']);

			\asset\AssetLib::delete($eAsset);

		}

	}

	/** L'écart se mesure à la clôture : aucun bilan d'ouverture du même exercice n'en dit rien. */
	public function testOpeningBalanceSheet(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		$this->assertScreen([], [], '2026', 'bilan d\'ouverture', ['balanceType' => \financialYear\DocumentLib::OPENING]);
		$this->assertScreen([], [], '2026', 'bilan d\'ouverture détaillé', ['balanceType' => \financialYear\DocumentLib::OPENING, 'type' => BalanceSheetLib::VIEW_DETAILED]);
		$this->assertScreen([], [], '2026', 'bilan d\'ouverture provisoire', ['balanceType' => \financialYear\DocumentLib::OPENING_PROVISIONAL]);
		$this->assertScreen(['215'], [...self::getPurchase('21540000', 12000.0)], '2026', 'bilan de clôture');

	}

	/** Chacun lit les comptes en écart, et ne reçoit que les liens des écrans qu'il peut ouvrir. */
	public function testReaders(): void {

		if($this->requireNoAsset() === FALSE) {
			return;
		}

		self::asset($this->financialYearByYear('2026'), ['accountNumber' => '213', 'accountLabel' => '21310000', 'value' => 1200.0]);
		$this->write('2026', '2313', '23130000', \journal\Operation::DEBIT, 5000.0);
		$label = $this->createWithoutThirdParty();

		$accounts = ['213', '215', '231', $label];
		$books = ['215', '231', $label];

		$this->assertScreen($accounts, [self::OPERATION, self::REGISTER, self::getAssetLink('21310000', 1200.0), ...self::getPurchase('21540000', 12000.0), ...self::getPurchase('23130000', 5000.0), self::THIRD_PARTY], '2026', 'qui tient la comptabilité', books: $books);

		// Le libellé d'une écriture n'est lu que par qui peut la traiter
		$countPurchases = fn(string $label) => substr_count($this->renderBalanceSheet($this->getInput('2026'), $label), 'Ligne du décor');

		$this->assertTrue($countPurchases('qui tient la comptabilité, les achats') > 0, 'qui tient la comptabilité lit les achats sans fiche');

		$cMember = \structure\MemberLib::getActiveByUser($this->getReader());

		if($this->assertDecorPresent($cMember->offsetExists($this->eStructure['id']), 'le compte '.self::EMAIL.' de F5') === FALSE) {
			return;
		}

		try {

			// Le rôle change dans les seules adhésions que ce processus garde en mémoire
			$cMember[$this->eStructure['id']]['role'] = $this->getRole(\structure\Role::LIMITED);
			$this->assertScreen($accounts, [self::REGISTER, self::getAssetLink('21310000', 1200.0)], '2026', 'qui consulte la comptabilité', books: $books);
			$this->assertEquals(0, $countPurchases('qui consulte la comptabilité, les achats'), 'qui consulte la comptabilité ne lit pas les achats à traiter');

			$cMember[$this->eStructure['id']]['role'] = $this->getRole(\structure\Role::DENIED);
			$this->assertScreen($accounts, [], '2026', 'qui n\'a que l\'analyse', books: []);
			$this->assertEquals(0, $countPurchases('qui n\'a que l\'analyse, les achats'), 'qui n\'a que l\'analyse ne lit aucun libellé d\'écriture');

			// Le tracteur est en 2181 au registre : les fiches d'un bien sur deux comptes sont nommées dans un autre encart
			self::asset($this->financialYearByYear('2026'), ['accountNumber' => '218', 'accountLabel' => '21810000', 'value' => 12000.0]);
			$this->assertScreen(['213', '231', '215', '218', $label], [], '2026', 'qui n\'a que l\'analyse, un bien sur deux comptes', books: []);

			// Ce que l'écran cache est bien ce que les pages refusent
			foreach(['asset/amortization' => '/@/immobilisations', 'journal/book' => '/@/journal/grand-livre'] as $request => $name) {

				$thrown = $this->replayPage($request, $name, 'GET', $this->getReader(), $this->getInput('2026'));
				$this->assertTrue($thrown instanceof \NotAllowedAction, 'l\'analyse seule n\'ouvre pas '.$name.' : '.$this->describeThrown($thrown));

			}

		} finally {
			\structure\MemberLib::clearCache();
		}

	}

	/** Sans exercice ouvert, ni écriture ni import n'est proposé : les deux seraient refusés. Avec un, la phrase nomme celui où mène le bouton. */
	public function testNoOpenYear(): void {

		$eFinancialYear = $this->financialYearByYear('2025');

		if($this->assertDecorPresent($eFinancialYear->isClosed(), 'F5 a 2025 clos') === FALSE) {
			return;
		}

		$render = fn(\financialYear\FinancialYear $eFinancialYearOpen, bool $isUpdatable) => new BalanceSheetUi()->getAssetDiscrepancies(
			$this->eStructure, $eFinancialYear, $eFinancialYearOpen, $this->getGroups($isUpdatable, isFrozen: TRUE, hashes: ['zzA', 'zzB']), new \Collection()
		);

		$getLinks = fn(\financialYear\FinancialYear $eFinancialYearOpen) => $this->readLinks(fn() => $render($eFinancialYearOpen, TRUE));

		$year = '/exercice/'.$eFinancialYear['id'];
		$register = $year.self::REGISTER;
		$entries = fn(string $class) => $year.self::JOURNAL.$class.'&hash=zzA%2CzzB&financialYearReset';
		$create = fn(string $class) => self::CREATE.'?structure='.self::STRUCTURE.'&classPrefix='.$class;

		$this->assertEquals([$register, $entries('205'), $create('205'), $entries('231'), $create('231'), $register], $getLinks(new \financialYear\FinancialYear()), 'aucun exercice ouvert');

		$open = '?structure='.self::STRUCTURE.'&financialYear='.$this->financialYearByYear('2026')['id'];

		$this->assertEquals(
			[self::OPERATION.$open, $register, $entries('205'), $create('205'), $entries('231'), $create('231'), $register, self::OPERATION.$open],
			$getLinks($this->financialYearByYear('2026')),
			'un exercice ouvert'
		);

		foreach(['une fiche à corriger' => [TRUE, 3], 'toutes figées' => [FALSE, 0]] as $label => [$isUpdatable, $cases]) {

			$this->assertEquals(
				$cases,
				preg_match_all('/<li>/', $this->read(fn() => $render(new \financialYear\FinancialYear(), $isUpdatable))),
				$label.' : seuls les gestes sur la fiche sont proposés sans exercice ouvert, sans cas vide'
			);

			$getYears = function(\financialYear\FinancialYear $eFinancialYearOpen) use ($render, $isUpdatable): array {

				preg_match_all('/enregistrez(?:-la)? dans l\'exercice (\w+)/', $this->read(fn() => $render($eFinancialYearOpen, $isUpdatable)), $matches);

				return $matches[1];

			};

			$this->assertEquals([], $getYears(new \financialYear\FinancialYear()), $label.' : aucune écriture demandée sans exercice ouvert');
			$this->assertEquals(['2026', '2026', '2026'], $getYears($this->financialYearByYear('2026')), $label.' : l\'écriture qui manque, et le montant à passer dans chaque encart');

		}

	}

	/**
	 * Une fiche figée n'est ni corrigée ni supprimée, et le registre le refuserait : ces gestes ne sont proposés que s'il en
	 * reste une à changer. L'écriture qui passe le montant, elle, est toujours proposée. Si la fiche est en double, une
	 * écriture ferait entrer au bilan un bien qui n'existe pas : l'encart prévient.
	 */
	public function testFrozenAsset(): void {

		foreach(['2025', '2026'] as $year) {

			foreach([
				'aucune figée' => [TRUE, FALSE, ['corriger ou supprimer la fiche' => 4, 'passer le montant' => 2, 'ce qui la fige' => 0, 'en double, aucune écriture' => 0]],
				'une figée, une libre' => [TRUE, TRUE, ['corriger ou supprimer la fiche' => 4, 'passer le montant' => 2, 'ce qui la fige' => 2, 'en double, aucune écriture' => 1]],
				'toutes figées' => [FALSE, TRUE, ['corriger ou supprimer la fiche' => 0, 'passer le montant' => 2, 'ce qui la fige' => 2, 'en double, aucune écriture' => 1]],
			] as $label => [$isUpdatable, $isFrozen, $expected]) {

				$html = $this->read(fn() => new BalanceSheetUi()->getAssetDiscrepancies(
					$this->eStructure, $this->financialYearByYear($year), $this->financialYearByYear('2026'), $this->getGroups($isUpdatable, $isFrozen), new \Collection()
				));

				$this->assertEquals($expected, array_map(fn(string $pattern) => preg_match_all($pattern, $html), [
					'corriger ou supprimer la fiche' => '/supprimez-la|corrigez-la|corrigez-le/i',
					'passer le montant' => '/ses amortissements s\'ils sont aussi sur le mauvais compte/',
					'ce qui la fige' => '/ne peuvent plus être corrigées ni supprimées/',
					'en double, aucune écriture' => '/n\'enregistrez pas d\'écriture/',
				]), $year.', '.$label);

			}

		}

	}

	/** Un bien dont la fiche est sur un autre compte paraît sans fiche : la chercher vient avant d'en créer une, qui ferait doublon. */
	public function testSearchBeforeCreating(): void {

		$groups = $this->getGroups(TRUE, FALSE);

		foreach([
			'des écarts des deux sens' => [['withoutAssetInProgress' => []] + $groups, ['existe déjà sur un autre compte', 'Sinon, créez la fiche']],
			'aucune fiche sans écriture' => [['withoutOperation' => [], 'withoutAssetInProgress' => []] + $groups, ['Créez la fiche de chaque bien']],
			'une immobilisation en cours, des écarts des deux sens' => [['withoutAsset' => []] + $groups, ['existe déjà sur un autre compte', 'Sinon, créez la fiche']],
			'une immobilisation en cours, aucune fiche sans écriture' => [['withoutOperation' => [], 'withoutAsset' => []] + $groups, ['Créez la fiche de chaque bien']],
		] as $label => [$groupsRead, $expected]) {

			$html = $this->read(fn() => new BalanceSheetUi()->getAssetDiscrepancies(
				$this->eStructure, $this->financialYearByYear('2026'), $this->financialYearByYear('2026'), ['otherAccount' => []] + $groupsRead, new \Collection()
			));

			preg_match_all('/existe déjà sur un autre compte|(?:Sinon, )?créez la fiche(?: de chaque bien)?/iu', $html, $matches);

			$this->assertEquals($expected, $matches[0], $label.' : les gestes dans l\'ordre où les faire');

		}

	}

	/** Seule à être proposée, l'écriture qui manque n'est annoncée par aucune liste : la phrase dit de quel bien elle parle. */
	public function testOnlyCaseNamesTheAsset(): void {

		foreach([
			'toutes figées' => [FALSE, FALSE, [0, 1, 0]],
			'une fiche à corriger' => [TRUE, FALSE, [3, 0, 1]],
			'toutes figées, des écarts des deux sens' => [FALSE, TRUE, [2, 0, 1]],
		] as $label => [$isUpdatable, $isEitherWay, $expected]) {

			$groups = $this->getGroups($isUpdatable, isFrozen: TRUE);

			if($isEitherWay === FALSE) {
				$groups = ['withoutOperation' => $groups['withoutOperation']] + array_map(fn() => [], $groups);
			}

			$html = $this->read(fn() => new BalanceSheetUi()->getAssetDiscrepancies(
				$this->eStructure, $this->financialYearByYear('2025'), $this->financialYearByYear('2026'), $groups, new \Collection()
			));

			$this->assertEquals(
				$expected,
				array_map(fn(string $pattern) => preg_match_all($pattern, $html), ['/<li>/', '/l\'écriture d\'un bien manque/', '/son écriture manque/']),
				$label.' : les cas en liste, le bien nommé, le bien annoncé par la liste'
			);

		}

	}

	/** Un bien sans écriture, un sans fiche, un sur deux comptes et une immobilisation en cours sans fiche, les achats `$cOperation` et les groupes d'écritures `$hashes` sous les comptes sans fiche. */
	private function getGroups(bool $isUpdatable, bool $isFrozen, \Collection $cOperation = new \Collection(), array $hashes = []): array {

		$getDiscrepancy = fn(float $register, float $journal) => [
			'register' => $register,
			'journal' => $journal,
			'gap' => $register - $journal,
			'isUpdatable' => $isUpdatable,
			'isFrozen' => $isFrozen,
			'cAsset' => new \Collection(),
			'cOperation' => new \Collection(),
		];

		$groups = \asset\AssetLib::groupBrutDiscrepancies([
			'205' => $getDiscrepancy(0.0, 700.0),
			'213' => $getDiscrepancy(1200.0, 0.0),
			'215' => $getDiscrepancy(0.0, 3000.0),
			'218' => $getDiscrepancy(3000.0, 0.0),
			'231' => $getDiscrepancy(0.0, 5000.0),
		]);

		$groups['withoutAsset']['205'] = ['cOperation' => $cOperation, 'hashes' => $hashes] + $groups['withoutAsset']['205'];
		$groups['withoutAssetInProgress']['231'] = ['cOperation' => $cOperation, 'hashes' => $hashes] + $groups['withoutAssetInProgress']['231'];

		return $groups;

	}

	/**
	 * Les écritures sans tiers d'un exercice clos ne sont plus à compléter ni à annuler : l'encart mène au bilan ouvert qui
	 * le suit, et à rien quand la structure n'en a pas. À l'ouverture, une nouvelle écriture reste possible.
	 */
	public function testThirdPartyByYear(): void {

		$eFinancialYearClosed = $this->financialYearByYear('2025');
		$eFinancialYearOpen = $this->financialYearByYear('2026');

		if($this->assertDecorPresent($eFinancialYearClosed->isClosed() and $eFinancialYearOpen->acceptAdd(), 'F5 a 2025 clos et 2026 ouvert') === FALSE) {
			return;
		}

		foreach([
			'exercice clos' => [$eFinancialYearClosed, $eFinancialYearOpen, FALSE, ['/exercice/'.$eFinancialYearOpen['id'].'/etats-financiers/bilan']],
			'exercice clos, aucun exercice ouvert' => [$eFinancialYearClosed, new \financialYear\FinancialYear(), FALSE, []],
			'bilan d\'ouverture' => [$eFinancialYearOpen, $eFinancialYearOpen, TRUE, [self::OPERATION.'?structure='.self::STRUCTURE.'&financialYear='.$eFinancialYearOpen['id']]],
		] as $label => [$eFinancialYear, $eFinancialYearLink, $isOpening, $links]) {

			$linksRead = $this->readLinks(fn() => new BalanceSheetUi()->getWithoutThirdParty(
				$this->eStructure, $eFinancialYear, $eFinancialYearLink, $isOpening,
				['40100131' => ['offset' => 0.0, 'opposed' => 50.0]], [], [], new \Collection()
			));

			$this->assertEquals($links, $linksRead, $label.' : où mène l\'encart');

		}

	}

	/** Un montant déjà compensé ne demande rien : un compte qui n'a que lui n'est pas nommé, et un compte compensé en partie ne montre que son reste. */
	public function testOffsetAmountIsNotShown(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		$cAccount = \account\AccountLib::askByClasses(['411'], $eFinancialYear);

		$getAmounts = function(array $offsets) use($eFinancialYear, $cAccount): array {

			$html = $this->read(fn() => new BalanceSheetUi()->getWithoutThirdParty($this->eStructure, $eFinancialYear, $eFinancialYear, FALSE, $offsets, NULL, [], $cAccount));

			if($html === '') {
				return [];
			}

			$document = new \DOMDocument();
			$document->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);
			$path = new \DOMXPath($document);

			$amounts = [];

			foreach($path->query(self::ROWS) as $node) {
				$amounts[trim($path->query('*[1]', $node)->item(0)->textContent)] = trim($path->query('*[2]', $node)->item(0)->textContent);
			}

			return $amounts;

		};

		$offsetOnly = ['40100131' => ['offset' => 30.0, 'opposed' => 0.0]];
		$offsetPartly = ['41100131' => ['offset' => 20.0, 'opposed' => 50.0]];

		$this->assertEquals([], $getAmounts($offsetOnly), 'compensé en entier : aucun encart');
		$this->assertEquals(['41100131 '.$cAccount['411']['description'] => \util\TextUi::money(50.0)], $getAmounts($offsetOnly + $offsetPartly), 'compensé en partie : le reste seul, sous le nom de son compte, et pas l\'autre compte');

	}

	/** Ce que `$render` rend à qui tient la comptabilité. */
	private function read(\Closure $render): mixed {

		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getReader());

		try {
			return $render();
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

	/** Les adresses d'un encart rendu à qui tient la comptabilité, hors celles des comptes, qui mènent au grand livre. */
	private function readLinks(\Closure $render): array {

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="utf-8"?>'.$this->read($render), LIBXML_NOERROR);

		$links = [];

		foreach(new \DOMXPath($document)->query('//a[not(contains(@href, "/grand-livre?"))]') as $link) {
			$links[] = str_replace('/'.self::STRUCTURE.'/exercice/', '/exercice/', $link->getAttribute('href'));
		}

		return $links;

	}

	/**
	 * Les comptes nommés au-dessus du bilan, dans l'ordre où l'écran les donne : l'écriture qui manque, puis la fiche qui
	 * manque, chacune par numéro de compte. Puis ceux qui mènent au grand livre (`$books`, tous par défaut), les gestes
	 * proposés, les fiches nommées et, si `$others` est donné, le nombre de celles qui ne le sont pas.
	 */
	private function assertScreen(array $accounts, array $links, string $year, string $label, array $input = [], ?array $books = NULL, ?int $others = NULL): void {

		$html = $this->renderBalanceSheet($input + $this->getInput($year), $label);

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);
		$path = new \DOMXPath($document);

		$read = [];
		$booksRead = [];
		$othersRead = 0;

		// Le compte est suivi de son nom, et l'encart d'un bien sur deux comptes les donne dans un tableau
		foreach($path->query(self::ROWS.' | //div[contains(@class, "util-block-todo")]//tbody/tr/td[1]') as $node) {

			$cells = trim(($node->nodeName === 'td' ? $node : $path->query('*[1]', $node)->item(0))->textContent);

			foreach($path->query('.//a', $node) as $link) {

				if(preg_match('/(?:livre-journal\?accountLabel=(?=.*&financialYearReset)|classPrefix=)(\d+)/', $link->getAttribute('href'), $matches) === 1) {
					$this->assertTrue(str_starts_with($cells, $matches[1]) or end($read) === $matches[1], $label.' : le geste de la ligne « '.$cells.' » porte sur son compte');
				}

			}

			if(preg_match('/^(\d+) autres? fiche/', $cells, $matches) === 1) {
				$othersRead += (int)$matches[1];
				continue;
			}

			// La ligne d'un achat ou d'une fiche suit celle de son compte
			if(preg_match('/^\d++(?! autres? écriture)/', $cells, $matches) === 0) {
				continue;
			}

			$account = $matches[0];
			$read[] = $account;

			foreach($path->query('.//a[contains(@href, "/grand-livre?")]', $node) as $link) {
				$this->assertTrue(str_ends_with($link->getAttribute('href'), '/grand-livre?accountLabel='.$account), $label.' : le compte '.$account.' mène à ses écritures ('.$link->getAttribute('href').')');
				$booksRead[] = $account;
			}

		}

		$this->assertEquals($accounts, $read, $label.' : les comptes nommés');
		$this->assertEquals($books ?? $accounts, $booksRead, $label.' : les comptes qui mènent au grand livre');

		if($others !== NULL) {
			$this->assertEquals($others, $othersRead, $label.' : les fiches qui ne sont pas nommées');
		}

		$linksRead = [];

		// Une adresse que le test ne connaît pas reste entière, et la comparaison la nomme
		foreach($path->query('//div[starts-with(@class, "util-block-")]//a[contains(@class, "btn") or contains(@href, "/immobilisation/") or contains(@href, "'.self::ENTRY.'")]') as $link) {

			$href = $link->getAttribute('href');

			if(preg_match('/\/immobilisation\/(\d+)\?structure='.self::STRUCTURE.'$/', $href, $matches) === 1) {

				$eAsset = \asset\AssetLib::getById((int)$matches[1]);
				$row = $path->query('ancestor::*[self::td or contains(concat(" ", @class, " "), " util-row ")]', $link)->item(0);
				$values = [$eAsset['description'], \util\TextUi::money($eAsset['value'])];

				if($row->nodeName !== 'td' and $eAsset['acquisitionDate'] !== NULL) {
					$values[] = \util\DateUi::numeric($eAsset['acquisitionDate']);
				}

				foreach($values as $value) {
					$this->assertTrue(str_contains($row->textContent, $value), $label.' : la ligne de la fiche dit « '.$value.' » (« '.$row->textContent.' »)');
				}

				$linksRead[] = self::getAssetLink($eAsset['accountLabel'], $eAsset['value']);
				continue;

			}

			// Un bien a pu être acheté avant l'exercice du bilan : ses écritures sont lues dans tous
			if(preg_match('/'.preg_quote(self::JOURNAL, '/').'(\d+)&hash=([^&]+)&financialYearReset$/', $href, $matches) === 1) {

				$hashes = \journal\OperationLib::splitHashes(urldecode($matches[2]));
				$hashesAccount = \journal\Operation::model()->whereHash('IN', $hashes)->whereAccountLabel('LIKE', $matches[1].'%')->whereIsOpening(FALSE)->getColumn('hash');

				$this->assertEquals([], array_diff($hashes, $hashesAccount), $label.' : les écritures à ouvrir sont celles du compte '.$matches[1]);

				$linksRead[] = self::getEntries($matches[1], count($hashes));
				continue;

			}

			if(preg_match('/('.preg_quote(self::CREATE, '/').'|'.preg_quote(self::ATTACH, '/').'|'.preg_quote(self::ENTRY, '/').')\?structure='.self::STRUCTURE.'&(?:operation|id)=(\d+)$/', $href, $matches) === 1) {

				$eOperation = \journal\OperationLib::getByIdWithElements((int)$matches[2]);
				$row = $path->query('ancestor::*[self::td or contains(concat(" ", @class, " "), " util-row ")]', $link)->item(0);
				$values = [$eOperation['description'], \util\TextUi::money($eOperation['type'] === \journal\Operation::CREDIT ? -$eOperation->amountLeftToAttachToAsset() : $eOperation->amountLeftToAttachToAsset())];

				if($row->nodeName !== 'td') {
					$values[] = \util\DateUi::numeric($eOperation['date']);
				}

				foreach($values as $value) {
					$this->assertTrue(str_contains($row->textContent, $value), $label.' : la ligne de l\'achat dit « '.$value.' » (« '.$row->textContent.' »)');
				}

				$linksRead[] = self::getPurchaseLink($matches[1], $eOperation['accountLabel'], $eOperation->amountLeftToAttachToAsset());
				continue;

			}

			if(preg_match('/'.preg_quote(self::CREATE, '/').'\?structure='.self::STRUCTURE.'&classPrefix=(\d+)$/', $href, $matches) === 1) {
				$linksRead[] = self::CREATE.' '.$matches[1];
				continue;
			}

			$linksRead[] = array_find(
				[self::REGISTER, self::REGISTER_IN_PROGRESS, self::OPERATION, self::THIRD_PARTY],
				fn(string $address) => $address === self::THIRD_PARTY ? str_contains($href, $address) : (str_ends_with($href, $address) or str_contains($href, $address.'?'))
			) ?? $href;

			// Une écriture et un import n'entrent que dans un exercice ouvert, que l'adresse nomme
			if(str_contains($href, self::OPERATION)) {
				$this->assertTrue(str_ends_with($href, '&financialYear='.$this->financialYearByYear('2026')['id']), $label.' : le geste mène à l\'exercice ouvert ('.$href.')');
			}

		}

		sort($linksRead);
		sort($links);

		$this->assertEquals($links, $linksRead, $label.' : les gestes proposés');

	}

	/** Les liens d'un achat sans fiche, nommés par son compte et le montant qui n'en a pas : son écriture, sa fiche à créer, et une fiche de son compte où le rattacher quand il y en a une. */
	private static function getPurchase(string $accountLabel, float $amount, bool $isAttachable = FALSE): array {
		return [
			self::getEntryLink($accountLabel, $amount),
			self::getPurchaseLink(self::CREATE, $accountLabel, $amount),
			...($isAttachable ? [self::getPurchaseLink(self::ATTACH, $accountLabel, $amount)] : []),
		];
	}

	private static function getEntryLink(string $accountLabel, float $amount): string {
		return self::getPurchaseLink(self::ENTRY, $accountLabel, $amount);
	}

	/** Le lien des écritures d'un compte, et le nombre de celles qu'il ouvre. */
	private static function getEntries(string $class, int $count): string {
		return self::JOURNAL.$class.' : '.$count;
	}

	private static function getPurchaseLink(string $address, string $accountLabel, float $amount): string {
		return $address.' achat '.$accountLabel.' '.$amount;
	}

	/** Le lien d'une fiche absente du bilan, nommée par son compte et sa valeur. */
	private static function getAssetLink(string $accountLabel, float $value): string {
		return 'fiche '.$accountLabel.' '.$value;
	}

	private function renderBalanceSheet(array $input, string $label): string {

		$eUser = $this->getReader();

		$request = 'overview/index';

		$thrown = $this->replayPage($request, '/@/etats-financiers/{view}', 'GET', $eUser, $input);

		if($this->assertTrue($thrown instanceof \ViewAction, $label.' : le bilan s\'ouvre ('.$this->describeThrown($thrown).')') === FALSE) {
			return '';
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		if($this->assertFalse($data->isBalanceSheetEmpty, $label.' : le bilan n\'est pas vide') === FALSE) {
			return '';
		}

		$view = $this->getView($request, AnalyzeLib::TAB_BALANCE_SHEET);

		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		// La page a rendu la session : sans le compte, l'écran se dessinerait comme pour un inconnu
		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);

		$level = ob_get_level();
		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {

			\user\ConnectionLib::setOnline($eUserOnline);

			$html = '';

			while(ob_get_level() > $level) {
				$html = ob_get_clean().$html;
			}

		}

		return $html;

	}

	private function getInput(string $year): array {
		return [
			'view' => 'bilan',
			'financialYear' => (string)$this->financialYearByYear($year)['id'],
			'structure' => (string)self::STRUCTURE,
		];
	}

	private function getReader(): \user\User {
		return \user\UserLib::getByEmail(self::EMAIL);
	}

	/** Un rôle qui lit l'analyse de la comptabilité, et la comptabilité elle-même selon `$accounting`. */
	private function getRole(string $accounting): \structure\Role {
		return new \structure\Role([
			'admin' => FALSE,
			'accounting' => $accounting,
			'accountingAnalyze' => TRUE,
			'selling' => FALSE,
			'planning' => \structure\Role::DENIED,
			'productionAnalyze' => FALSE,
			'productionObserve' => FALSE,
			'commercialisationAnalyze' => FALSE,
		]);
	}

	/** Une dette nommée et un règlement sans tiers, saisis tous deux : le bilan nomme le compte sans rien compenser. */
	private function createWithoutThirdParty(): string {

		$label = '40100131';

		// Sans build() : il ne vérifierait que le nom, que le cas pose lui-même
		$eThirdParty = new \thirdParty\ThirdParty(['name' => 'Tiers du décor '.uniqid()]);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$this->write('2026', '401', $label, \journal\Operation::CREDIT, 50.0, $eThirdParty);
		$this->write('2026', '401', $label, \journal\Operation::DEBIT, 50.0);

		return $label;

	}

	private function write(string $year, string $accountNumber, string $accountLabel, string $type, float $amount, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty()): \journal\Operation {

		return \journal\OperationLib::createFromValues([
			'financialYear' => $this->financialYearByYear($year)['id'],
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'accountNumber' => $accountNumber,
			'accountLabel' => $accountLabel,
			'thirdParty' => $eThirdParty->empty() ? NULL : $eThirdParty['id'],
			'date' => $year.'-06-15',
			'description' => 'Ligne du décor',
			'document' => 'Décor',
			'type' => $type,
			'amount' => $amount,
			'vatRate' => 0,
		]);

	}

	/** Le tracteur du décor n'a aucune fiche, et les deux exercices sont dans l'état que les cas supposent. */
	private function requireNoAsset(): bool {

		return (
			$this->assertDecorPresent(\asset\Asset::model()->count() === 0, 'aucune fiche d\'immobilisation sur F5') and
			$this->assertDecorPresent($this->financialYearByYear('2025')->isClosed() and $this->financialYearByYear('2026')->acceptAdd(), 'F5 a 2025 clos et 2026 ouvert')
		);

	}

}
?>
