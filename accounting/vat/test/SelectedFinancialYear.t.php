<?php
namespace vat;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La période de la page de TVA et de ses gestes, quand l'exercice sélectionné n'est pas le sien. En janvier, l'exercice
 * qui s'ouvre ne propose plus novembre, dont l'échéance est passée en décembre : une adresse de novembre montrait
 * décembre, et le dépôt partait sur lui. Le titre, la date limite, les montants et le dépôt désignent la même période.
 *
 * Le décor joue 2024 et 2025, qui portent des écritures.
 *
 * Lancement : dev/test package=vat file=SelectedFinancialYear
 */
class SelectedFinancialYearTest extends \preaccounting\FecFixtureTest {

	use \structure\PageReplayFixture;

	const NOVEMBER = ['2024-11-01', '2024-11-30'];
	const DECEMBER = ['2024-12-01', '2024-12-31'];

	/** Une case saisie à la main, qui distingue les montants d'une déclaration de ceux d'une autre. */
	const FIELD = '0207';

	/** Les identifiants des exercices du décor : leur année ne se lit plus une fois leurs dates changées. */
	private array $years = [];

	public function init(): void {

		parent::init();

		$this->eStructure = \structure\StructureLib::getById(self::STRUCTURE);

		\user\ConnectionLib::setOnline($this->getUser());

	}

	public function setUp(): void {

		parent::setUp();

		$this->setYears('2025-01-10', \financialYear\FinancialYear::MONTHLY);

	}

	/** Le jour, et la fréquence des trois exercices ouverts, dont chacun peut recevoir d'autres dates. */
	private function setYears(string $day, string $frequency, array $dates = []): void {

		$this->setClock($day.' 10:00:00');

		foreach(['2024', '2025', '2026'] as $year) {

			$eFinancialYear = $this->findFinancialYearByYear($year);

			\financialYear\FinancialYear::model()->update($eFinancialYear, [
				'status' => \financialYear\FinancialYear::OPEN,
				'closeDate' => NULL,
				'vatSystem' => ($frequency === \financialYear\FinancialYear::ANNUALLY) ? \financialYear\FinancialYear::REEL_SIMPLIFIE : \financialYear\FinancialYear::REEL_NORMAL,
				'vatFrequency' => $frequency,
			]);

			$this->years[$year] = $eFinancialYear['id'];

		}

		foreach($dates as $year => [$startDate, $endDate]) {
			\financialYear\FinancialYear::model()->update(new \financialYear\FinancialYear(['id' => $this->years[$year]]), ['startDate' => $startDate, 'endDate' => $endDate]);
		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Le même réglage sur les trois exercices. */
	private function updateYears(array $values): void {

		\financialYear\FinancialYear::model()->whereId('IN', array_values($this->years))->update($values);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function getYear(string $year): \financialYear\FinancialYear {
		return \financialYear\FinancialYearLib::getAll()[$this->years[$year]];
	}

	private function getUser(): \user\User {
		return \user\User::model()->select(\user\User::getSelection())->whereEmail('decor.f1.admin@example.org')->get();
	}

	/** Ce que l'écran montre de la comptabilité, que l'enregistrement compare à la base. */
	private function getShown(array $period, Declaration $eDeclaration): array {

		$eFinancialYear = VatLib::getPeriodForDates($this->eStructure, $this->getYear('2024'), ...$period)['financialYear'];

		return ['fields' => VatLib::getCollectedData($this->eStructure, $eFinancialYear, VatLib::getSearchForPeriod(...$period), 0, $eDeclaration), 'invoicings' => []];

	}

	/** Un brouillon enregistré par le geste du produit, dont la case saisie vaut `$amount`. */
	private function draft(array $period, int $amount): Declaration {

		[$from, $to] = $period;
		$found = VatLib::getPeriodForDates($this->eStructure, $this->getYear('2024'), $from, $to);
		$data = VatLib::getVatDataToSave($this->eStructure, $found['financialYear'], VatLib::getSearchForPeriod($from, $to), [self::FIELD => $amount], FALSE);

		DeclarationLib::saveCerfa($this->eStructure, $found['financialYear'], $from, $to, $data, $found['limit'], FALSE, shown: $this->getShown($period, new Declaration()));

		return DeclarationLib::getByDates($from, $to);

	}

	private function replay(string $year, string $name, array $input, string $method = 'POST', ?\stdClass $data = NULL, string $request = 'vat/vat'): \Throwable {

		$eUser = $this->getUser();
		$viewsCached = new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached');
		$initial = $viewsCached->getValue();
		$viewsCached->setValue(NULL, ['structure-member-view-'.static::STRUCTURE.'-'.$eUser['id'] => ['viewAccountingYear' => $this->years[$year]]] + $initial);

		try {
			return $this->replayPage($request, $name, $method, $eUser, ['structure' => (string)static::STRUCTURE] + $input, data: $data);
		} finally {
			$viewsCached->setValue(NULL, $initial);
		}

	}

	/**
	 * Ce que l'écran affiche : sa période et sa date limite, le montant saisi du formulaire et ce qui a changé depuis,
	 * et la déclaration que dépose son bouton.
	 */
	private function open(string $year, string $from, string $tab = '', Declaration $eDeclaration = new Declaration()): array|string {

		$data = new \stdClass();
		$thrown = $this->replay($year, '/declaration-de-tva', ['from' => $from, 'tab' => $tab] + ($eDeclaration->empty() ? [] : ['id' => (string)$eDeclaration['id']]), 'GET', $data);

		if($thrown instanceof \ViewAction === FALSE) {
			return get_class($thrown);
		}

		$shown = ['period' => [$data->vatParameters['from'], $data->vatParameters['to']], 'limit' => $data->vatParameters['limit']];

		if($tab === '') {

			$html = new VatUi()->getGeneralTab($data->eStructure, $data->eStructureDeclarant, $data->eFinancialYear, $data->eFinancialYearCerfa, $data->vatParameters, $data->cerfaType, $data->eDeclaration, $data->vatChargeabilities, $data->ediOpen);

			$shown += $this->getButton($html);

		} else if($tab === 'cerfa') {

			// Une écriture comptée, que le décor de 2024 n'a pas : c'est elle qui fait confirmer le dépôt depuis le formulaire
			$data->vatParameters['nOperationPending'] = 1;

			$html = new VatUi()->getCerfa(
				$data->eStructure,
				$data->cerfaClass,
				$data->cerfa,
				$data->precision,
				$data->vatParameters,
				hasData: (empty($data->check['sales']) === FALSE or empty($data->check['taxes']) === FALSE),
				adarBase: $data->adarBase,
				adarTax: $data->adarTax,
				adarIsDue: $data->adarIsDue,
				adarSubsidyAccounts: $data->adarSubsidyAccounts,
				unverifiedSubsidies: $data->unverifiedSubsidies,
				cOperationSubsidyToReceive: $data->cOperationSubsidyToReceive,
				cOperationVatReversalEntered: $data->cOperationVatReversalEntered,
				cerfaVersionGap: $data->cerfaVersionGap,
				eDeclarationPrevious: $data->eDeclarationPrevious,
				computedFields: $data->computedFields,
				expertMode: $data->expertMode,
				collectedData: $data->collectedData,
				rateTax: $data->rateTax,
				isDeclared: $data->isDeclared,
				accountingChanges: $data->accountingChanges,
				caughtUp: $data->caughtUp,
				eDeclarationRefundUnanswered: $data->eDeclarationRefundUnanswered,
			);

			$shown += $this->getButton($html);
			$shown['declaration'] = $data->cerfa['eDeclaration']['from'];
			$shown['amount'] = (int)$data->cerfa[self::FIELD];
			$shown['changes'] = $data->accountingChanges;

		} else if($tab === 'history') {

			$shown['listed'] = array_column($data->allPeriods, 'from');

		}

		return $shown;

	}

	/** La déclaration que dépose le bouton de cet écran, et les dates que dit sa confirmation. */
	private function getButton(string $html): array {

		if(preg_match('/declaration:doUpdateDeclareStatus[^"]*" post-id="(\d+)"[^>]*data-confirm="([^"]*)"/', $html, $matches) !== 1) {
			return ['button' => NULL, 'confirm' => NULL];
		}

		preg_match_all('#\d{2}/\d{2}/\d{4}#', $matches[2], $dates);

		return ['button' => DeclarationLib::getById((int)$matches[1])['from'], 'confirm' => $dates[0]];

	}

	/** Ce que l'écran d'une déclaration doit afficher, sous cet onglet. */
	private function getExpected(string $selected, Declaration $eDeclaration, string $tab): array {

		$button = ['button' => $eDeclaration['from'], 'confirm' => [\util\DateUi::numeric($eDeclaration['from']), \util\DateUi::numeric($eDeclaration['to'])]];

		return [
			'period' => [$eDeclaration['from'], $eDeclaration['to']],
			'limit' => $eDeclaration['limit'],
		] + match($tab) {
			'' => $button,
			'cerfa' => $button + ['declaration' => $eDeclaration['from'], 'amount' => (int)$eDeclaration['data'][self::FIELD], 'changes' => []],
			'history' => ['listed' => array_column(VatLib::getAllPeriodForDeclaration($this->eStructure, $this->getYear($selected)), 'from')],
			default => [],
		};

	}

	/** Les gestes du formulaire, tels que le navigateur les envoie, et ce que chacun a levé. */
	private function post(string $year, Declaration $eDeclaration): array {

		$period = ['from' => $eDeclaration['from'], 'to' => $eDeclaration['to']];
		$shown = json_encode($this->getShown(array_values($period), $eDeclaration));
		$thrown = [];

		foreach([
			'/vat/computeCerfa' => [],
			'/vat/saveCerfa' => ['accounting_shown' => $shown, 'expertMode' => '1', self::FIELD => (string)$eDeclaration['data'][self::FIELD]],
			'/vat/doKeepAmounts' => ['accounting_shown' => $shown],
			'/vat/doMarkRectified' => [],
		] as $route => $input) {
			$thrown[$route] = get_class($this->replay($year, $route, $period + $input));
		}

		return $thrown;

	}

	private function getStates(): array {

		$states = [];

		foreach(Declaration::model()->select(['id', 'from', 'status', 'expertMode'])->sort(['from' => SORT_ASC])->getCollection() as $eDeclaration) {
			$states[$eDeclaration['from']] = $eDeclaration['status'].($eDeclaration['expertMode'] ? ', enregistrée' : '');
		}

		return $states;

	}

	/**
	 * `$asked` et `$other` en brouillon. Chaque onglet de `$asked`, avec et sans son numéro, ne montre qu'elle ; ses
	 * gestes n'enregistrent qu'elle ; le bouton de l'écran ne dépose qu'elle.
	 */
	private function checkPeriod(string $selected, array $asked, array $other, string $label): void {

		$label .= ', exercice '.$selected.' sélectionné';

		$eDeclaration = $this->draft($asked, 111);
		$this->draft($other, 222);

		foreach(['', 'cerfa', 'check', 'journal-sell', 'journal-buy', 'history'] as $tab) {

			$expected = $this->getExpected($selected, $eDeclaration, $tab);

			$this->assertEquals($expected, $this->open($selected, $asked[0], $tab), $label.', onglet '.($tab ?: 'général'));
			$this->assertEquals($expected, $this->open($selected, $asked[0], $tab, $eDeclaration), $label.', onglet '.($tab ?: 'général').', par son numéro');

		}

		$this->assertEquals(['/vat/computeCerfa' => \ViewAction::class] + array_fill_keys(['/vat/saveCerfa', '/vat/doKeepAmounts', '/vat/doMarkRectified'], \ReloadAction::class), $this->post($selected, $eDeclaration), $label.', les gestes');

		$expected = [$asked[0] => 'draft, enregistrée', $other[0] => 'draft'];
		ksort($expected);
		$this->assertEquals($expected, $this->getStates(), $label.', elle seule est enregistrée');

		// Le bouton de l'écran, tel que la page l'a rendu
		$from = $this->open($selected, $asked[0])['button'];
		$thrown = $this->replay($selected, 'doUpdateDeclareStatus', ['id' => (string)Declaration::model()->whereFrom($from)->getValue('id')], request: 'vat/declaration');

		$expected[$asked[0]] = 'declared, enregistrée';
		$this->assertEquals([\ReloadAction::class, $expected], [get_class($thrown), $this->getStates()], $label.', elle seule est déposée');

	}

	private function reset(): void {

		$this->tearDown();
		$this->setUp();

	}

	/** Le dépôt ordinaire de janvier : décembre, encore proposé par l'exercice qui s'ouvre. */
	public function testMonth(): void {

		foreach(['2025', '2024'] as $selected) {
			$this->reset();
			$this->checkPeriod($selected, self::DECEMBER, self::NOVEMBER, 'décembre');
		}

		// Novembre, que 2025 ne propose plus, et que 2026, deux exercices plus loin, ne propose pas non plus
		foreach(['2024', '2025', '2026'] as $selected) {
			$this->reset();
			$this->checkPeriod($selected, self::NOVEMBER, self::DECEMBER, 'novembre');
		}

	}

	public function testQuarter(): void {

		foreach(['2024', '2025'] as $selected) {
			$this->reset();
			$this->setYears('2025-01-10', \financialYear\FinancialYear::QUARTERLY);
			$this->checkPeriod($selected, ['2024-07-01', '2024-09-30'], ['2024-10-01', '2024-12-31'], 'troisième trimestre');
		}

	}

	/** L'annuelle de 2024 se dépose jusqu'en mai 2025 : 2025 la propose, 2026 non. */
	public function testYear(): void {

		foreach(['2024', '2025', '2026'] as $selected) {
			$this->reset();
			$this->setYears('2026-01-10', \financialYear\FinancialYear::ANNUALLY);
			$this->checkPeriod($selected, ['2024-01-01', '2024-12-31'], ['2025-01-01', '2025-12-31'], 'annuelle de 2024');
		}

	}

	/** Un exercice de juillet à juin : en juillet, celui qui s'ouvre propose juin et plus mai. */
	public function testShiftedYear(): void {

		foreach(['2024', '2025'] as $selected) {
			$this->reset();
			$this->setYears('2024-07-10', \financialYear\FinancialYear::MONTHLY, ['2024' => ['2023-07-01', '2024-06-30'], '2025' => ['2024-07-01', '2025-06-30']]);
			$this->checkPeriod($selected, ['2024-05-01', '2024-05-31'], ['2024-06-01', '2024-06-30'], 'mai, exercice de juillet à juin');
		}

	}

	/** Au livre des recettes, dont la confirmation du dépôt a son propre texte. */
	public function testCashReceipts(): void {

		foreach(['2024', '2025'] as $selected) {
			$this->reset();
			$this->updateYears(['accountingMode' => \financialYear\FinancialYear::CASH_RECEIPTS, 'accountingType' => \financialYear\FinancialYear::CASH]);
			$this->checkPeriod($selected, self::NOVEMBER, self::DECEMBER, 'novembre, livre des recettes');
		}

	}

	/** Le détail de la ligne 14 du 3517-AGR est celui de la période demandée, ou n'existe pas. */
	public function testDetail(): void {

		$this->setYears('2026-01-10', \financialYear\FinancialYear::ANNUALLY);
		$this->updateYears(['vatSystem' => \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE]);

		foreach(['2024', '2025', '2026'] as $selected) {

			$data = new \stdClass();
			$thrown = $this->replay($selected, '/declaration-de-tva/detail', ['from' => '2024-01-01', 'field' => '0600'], 'GET', $data);

			if($this->assertTrue($thrown instanceof \ViewAction, 'exercice '.$selected.' sélectionné, le détail s\'ouvre')) {
				$this->assertEquals(['2024-01-01', '2024-12-31'], [$data->vatParameters['from'], $data->vatParameters['to']], 'exercice '.$selected.' sélectionné, l\'annuelle de 2024');
			}

			$thrown = $this->replay($selected, '/declaration-de-tva/detail', ['from' => '2024-02-01', 'field' => '0600'], 'GET');
			$this->assertEquals(\NotExistsAction::class, get_class($thrown), 'exercice '.$selected.' sélectionné, une période inconnue');

		}

	}

	/** La TVA n'est plus due depuis 2025 : novembre 2024 s'ouvre quand 2024 est sélectionné, et la page n'existe pas quand c'est 2025. */
	public function testNoLongerLiable(): void {

		$eDeclaration = $this->draft(self::NOVEMBER, 111);

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->delete();
		\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', TRUE, '2020-01-01');
		\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', FALSE, '2025-01-01');
		\structure\ConfigurationLib::forget($this->eStructure);

		$this->assertEquals($this->getExpected('2024', $eDeclaration, ''), $this->open('2024', '2024-11-01'), 'exercice 2024 sélectionné');
		$this->assertEquals(\NotExistsAction::class, $this->open('2025', '2024-11-01'), 'exercice 2025 sélectionné');

		// Les réponses gardées en mémoire ne servent pas au cas suivant, dont la base est remise en état
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** Une période sans déclaration enregistrée est retrouvée aussi : c'est son premier enregistrement. */
	public function testNeverSaved(): void {

		$this->assertEquals([self::NOVEMBER, '2024-11-01'], [$this->open('2025', '2024-11-01')['period'], VatLib::getPeriodForDates($this->eStructure, $this->getYear('2025'), ...self::NOVEMBER)['from']]);

		$shown = json_encode($this->getShown(self::NOVEMBER, new Declaration()));
		$thrown = $this->replay('2025', '/vat/saveCerfa', ['from' => '2024-11-01', 'to' => '2024-11-30', 'accounting_shown' => $shown]);

		$this->assertEquals([\ReloadAction::class, ['2024-11-01' => 'draft']], [get_class($thrown), $this->getStates()]);

	}

	/**
	 * Un mois déposé en 2025, tenu au trimestre depuis : aucune règle ne produit plus sa période, relue sur la déclaration. Novembre 2024 se
	 * cherche au-delà, depuis 2026.
	 */
	public function testBeyondAFormerFrequency(): void {

		$this->setYears('2026-01-10', \financialYear\FinancialYear::MONTHLY);
		DeclarationLib::declare($this->draft(['2025-03-01', '2025-03-31'], 111));

		\financialYear\FinancialYear::model()->update($this->getYear('2025'), ['vatFrequency' => \financialYear\FinancialYear::QUARTERLY]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eDeclaration = $this->draft(self::NOVEMBER, 222);

		foreach(['', 'cerfa', 'check'] as $tab) {
			$this->assertEquals($this->getExpected('2026', $eDeclaration, $tab), $this->open('2026', '2024-11-01', $tab), 'novembre 2024, onglet '.($tab ?: 'général'));
		}

		$this->assertEquals(\ReloadAction::class, $this->post('2026', $eDeclaration)['/vat/saveCerfa'], 'son enregistrement');
		$this->assertEquals(['2025-03-01', '2025-03-31'], $this->open('2026', '2025-03-01')['period'], 'le mois déposé');

	}

	/** Une période qui n'existe pas n'en montre pas une autre, et n'enregistre rien. */
	public function testUnknownPeriod(): void {

		$this->draft(self::DECEMBER, 222);

		foreach(['2024-11-15', '2019-01-01', 'novembre'] as $from) {
			$this->assertEquals(\RedirectAction::class, $this->open('2025', $from), $from.', retour à la synthèse');
			$this->assertEquals(\NotExpectedAction::class, get_class($this->replay('2025', '/vat/saveCerfa', ['from' => $from, 'to' => '2024-11-30'])), $from.', enregistrement refusé');
		}

		// Le début de novembre et la fin de décembre ne font pas une période
		$this->assertEquals(\NotExpectedAction::class, get_class($this->replay('2025', '/vat/saveCerfa', ['from' => '2024-11-01', 'to' => '2024-12-31'])));
		$this->assertEquals(['2024-12-01' => 'draft'], $this->getStates());

	}

	/**
	 * Un numéro d'une autre période que la date : le menu garde le numéro et retire la date quand l'exercice change, et
	 * une adresse reprise pour une autre structure porte le numéro de la première.
	 */
	public function testNumberOfAnotherPeriod(): void {

		$eDeclarationNovember = $this->draft(self::NOVEMBER, 111);
		$eDeclarationDecember = $this->draft(self::DECEMBER, 222);

		foreach(['', 'cerfa'] as $tab) {
			$this->assertEquals($this->getExpected('2025', $eDeclarationDecember, $tab), $this->open('2025', '', $tab, $eDeclarationNovember), 'sans date, la période à déclarer, onglet '.($tab ?: 'général'));
			$this->assertEquals($this->getExpected('2025', $eDeclarationNovember, $tab), $this->open('2025', '2024-11-01', $tab, $eDeclarationDecember), 'la date demandée, onglet '.($tab ?: 'général'));
			$this->assertEquals($this->getExpected('2025', $eDeclarationNovember, $tab), $this->open('2025', '2024-11-01', $tab, new Declaration(['id' => 999999])), 'un numéro inconnu, onglet '.($tab ?: 'général'));
		}

	}

	/** Un brouillon du mois, l'exercice passé au trimestre depuis : aucune règle ne produit plus novembre. */
	public function testDraftOfAnotherFrequency(): void {

		$eDeclaration = $this->draft(self::NOVEMBER, 111);
		$this->setYears('2025-01-10', \financialYear\FinancialYear::QUARTERLY);

		foreach(['', 'cerfa'] as $tab) {
			$this->assertEquals($this->getExpected('2025', $eDeclaration, $tab), $this->open('2025', '2024-11-01', $tab, $eDeclaration), 'par son numéro, onglet '.($tab ?: 'général'));
		}

		$this->assertEquals(\ReloadAction::class, $this->post('2025', $eDeclaration)['/vat/saveCerfa']);
		$this->assertEquals(['2024-11-01' => 'draft, enregistrée'], $this->getStates());

	}

	/** La date de déduction d'une facture reçue, choisie depuis novembre. */
	public function testDeductionChoice(): void {

		foreach(['2024', '2025'] as $selected) {

			$this->reset();
			$this->draft(self::NOVEMBER, 111);

			$eInvoicing = $this->createInvoicingIn(120.00, 20.0, ['date' => '2024-11-12', 'vatDueDate' => '2024-11-12', 'paymentAmount' => 0.0]);
			$input = ['invoicing' => (string)$eInvoicing['id'], 'vatDeductionChoice' => \invoicing\Invoicing::PAYMENT];

			$thrown = $this->replay($selected, '/vat/doUpdateDeductionChoice', ['from' => '2024-11-01', 'to' => '2024-11-30'] + $input);

			$this->assertEquals([\ReloadAction::class, \invoicing\Invoicing::PAYMENT], [get_class($thrown), \invoicing\Invoicing::model()->whereId($eInvoicing['id'])->getValue('vatDeductionChoice')], 'exercice '.$selected.' sélectionné, novembre en brouillon');

		}

		// Novembre déposé, et décembre encore ouvert : le refus se lit sur la période demandée
		DeclarationLib::declare(DeclarationLib::getByDates(...self::NOVEMBER));
		$input['vatDeductionChoice'] = \invoicing\Invoicing::PERIOD;
		$this->replay('2025', '/vat/doUpdateDeductionChoice', ['from' => '2024-11-01', 'to' => '2024-11-30'] + $input);

		$this->assertEquals(\invoicing\Invoicing::PAYMENT, \invoicing\Invoicing::model()->whereId($eInvoicing['id'])->getValue('vatDeductionChoice'), 'novembre déposé, le choix ne change plus');

	}

}
