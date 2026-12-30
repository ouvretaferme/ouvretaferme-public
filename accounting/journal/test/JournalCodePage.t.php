<?php
namespace journal;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les interrupteurs d'un journal, joués par leur page. Deux disent ce que ses écritures deviennent à la clôture et à
 * l'ouverture : « extournable » (`journalCode:doUpdateIsReversable`) et « journal de bilan »
 * (`journalCode:doUpdateIsBilan`). Deux règlent les écrans : « affiché dans le livre-journal »
 * (`journalCode:doUpdateIsDisplayed`) et « numéros de pièce automatiques » (`journalCode:doUpdateDocumentNumberAuto`).
 *
 * Chaque réponse se relit en base, puis chez celui qui s'en sert : l'ouverture d'un exercice, qui contre-passe les
 * écritures des journaux extournables, la liste des journaux de bilan, les onglets du livre-journal, et la page de saisie,
 * qui propose le numéro de pièce suivant. Un second journal personnalisé ne bouge pas. Un journal du plan refuse les deux
 * premiers gestes. Un interrupteur qu'on éteint poste une valeur vide.
 *
 * Le décor : F5, exercices 2026 et 2027 ouverts. Les journaux de test y sont créés dans la transaction.
 *
 * Lancement : dev/test package=journal file=JournalCodePage
 */
class JournalCodePageTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	public function testReversableJournalIsReversedAtTheOpening(): void {

		[$eJournalCode, $eJournalCodeOther] = $this->createJournals();

		foreach([$eJournalCode, $eJournalCodeOther] as $eJournalCodeEntry) {
			$this->createOperation($eJournalCodeEntry);
		}

		$initial = $this->getReversed();

		$this->assertFalse(array_key_exists($eJournalCode['code'], $initial), 'un journal ordinaire n\'est pas contre-passé');

		$this->assertPosted('doUpdateIsReversable', $eJournalCode, ['isReversable' => '1']);

		$this->assertEquals([TRUE, FALSE], $this->getNature($eJournalCode), 'extournable en base, et toujours pas de bilan');
		$this->assertEquals([FALSE, FALSE], $this->getNature($eJournalCodeOther), 'l\'autre journal n\'a pas bougé');
		$this->assertEquals($initial + [$eJournalCode['code'] => ['60700000 credit 33.33']], $this->getReversed(), 'l\'ouverture contre-passe ses écritures, et aucune autre de plus');

		$this->assertPosted('doUpdateIsReversable', $eJournalCode, ['isReversable' => '']);

		$this->assertEquals([FALSE, FALSE], $this->getNature($eJournalCode), 'il ne l\'est plus');
		$this->assertEquals($initial, $this->getReversed(), 'l\'ouverture ne le contre-passe plus');

	}

	public function testBilanJournalJoinsTheBilanJournals(): void {

		[$eJournalCode, $eJournalCodeOther] = $this->createJournals();

		$initial = JournalCodeLib::getForBilan()->getIds();

		$this->assertFalse(in_array($eJournalCode['id'], $initial, TRUE), 'un journal ordinaire n\'est pas un journal de bilan');

		$this->assertPosted('doUpdateIsBilan', $eJournalCode, ['isBilan' => '1']);

		$this->assertEquals([FALSE, TRUE], $this->getNature($eJournalCode), 'journal de bilan en base, et toujours pas extournable');
		$this->assertEquals([FALSE, FALSE], $this->getNature($eJournalCodeOther), 'l\'autre journal n\'a pas bougé');
		$this->assertEquals([$eJournalCode['id']], array_values(array_diff(JournalCodeLib::getForBilan()->getIds(), $initial)), 'lui seul rejoint les journaux de bilan');

		$this->assertPosted('doUpdateIsBilan', $eJournalCode, ['isBilan' => '']);

		$this->assertEquals([FALSE, FALSE], $this->getNature($eJournalCode), 'il ne l\'est plus');
		$this->assertEquals($initial, JournalCodeLib::getForBilan()->getIds(), 'la liste est celle d\'avant');

	}

	public function testAJournalOfThePlanRefusesBoth(): void {

		$eJournalCode = JournalCode::model()
			->select(['id', 'isReversable', 'isBilan'])
			->whereCode(JournalSetting::JOURNAL_CODE_OD)
			->get();

		$this->assertEquals([FALSE, FALSE], $this->getNature($eJournalCode), 'le journal des opérations diverses n\'est ni l\'un ni l\'autre');

		foreach(['doUpdateIsReversable' => 'isReversable', 'doUpdateIsBilan' => 'isBilan'] as $action => $property) {

			$thrown = $this->post($action, $eJournalCode, [$property => '1']);

			$this->assertTrue(($thrown instanceof \NotExpectedAction and str_contains((string)$this->getRefusedText($thrown), 'acceptUpdateNature')), $action.' : un journal du plan ne se règle pas ('.$this->describeThrown($thrown).')');

		}

		$this->assertEquals([FALSE, FALSE], $this->getNature($eJournalCode), 'et rien n\'a changé');

	}

	public function testAHiddenJournalLeavesTheJournalTabs(): void {

		[$eJournalCode, $eJournalCodeOther] = $this->createJournals();

		$initial = $this->getTabs();
		$logs = $this->getLogs();

		$this->assertTrue((in_array($eJournalCode['id'], $initial, TRUE) and in_array($eJournalCodeOther['id'], $initial, TRUE)), 'les deux journaux ont leur onglet');

		$this->assertPosted('doUpdateIsDisplayed', $eJournalCode, ['isDisplayed' => '']);

		$this->assertEquals([FALSE, FALSE], $this->getSettings($eJournalCode), 'masqué en base, et toujours sans numéro automatique');
		$this->assertEquals([TRUE, FALSE], $this->getSettings($eJournalCodeOther), 'l\'autre journal n\'a pas bougé');
		$this->assertEquals([$eJournalCode['id']], array_values(array_diff($initial, $this->getTabs())), 'lui seul quitte les onglets');

		$this->assertPosted('doUpdateIsDisplayed', $eJournalCode, ['isDisplayed' => '1']);

		$this->assertEquals([TRUE, FALSE], $this->getSettings($eJournalCode), 'il est de nouveau affiché');
		$this->assertEquals($initial, $this->getTabs(), 'les onglets sont ceux d\'avant');

		// Le même envoi une seconde fois ne change rien
		$this->assertPosted('doUpdateIsDisplayed', $eJournalCode, ['isDisplayed' => '1']);

		$this->assertEquals([...$logs, $eJournalCode['id'].' isDisplayed', $eJournalCode['id'].' isDisplayed'], $this->getLogs(), 'le journal garde les deux changements, et eux seuls');

	}

	public function testAnAutomaticNumberIsOfferedAtTheEntry(): void {

		[$eJournalCode, $eJournalCodeOther] = $this->createJournals();

		// La plus haute pièce de 2026, d'où part la suite même si un autre journal la porte, et une plus haute encore en
		// 2027, qui n'y compte pas
		$this->createOperation($eJournalCodeOther, '900000044');
		$this->createOperation($eJournalCode, '900000077', '2027');

		if($this->assertDecorPresent(JournalCode::model()->whereDocumentNumberAuto(TRUE)->exists() === FALSE, 'une structure sans journal à numéros automatiques') === FALSE) {
			return;
		}

		$logs = $this->getLogs();

		$this->assertEquals(NULL, $this->getNextDocument($eJournalCode), 'un journal ordinaire ne propose aucun numéro');

		$this->assertPosted('doUpdateDocumentNumberAuto', $eJournalCode, ['documentNumberAuto' => '1']);

		$this->assertEquals([TRUE, TRUE], $this->getSettings($eJournalCode), 'automatique en base, et toujours affiché');
		$this->assertEquals([TRUE, FALSE], $this->getSettings($eJournalCodeOther), 'l\'autre journal n\'a pas bougé');
		$this->assertEquals(900000045, $this->getNextDocument($eJournalCode), 'la saisie propose le numéro qui suit la dernière pièce de l\'exercice, tous journaux confondus');

		$this->createOperation($eJournalCode, '900000045');

		$this->assertEquals(900000046, $this->getNextDocument($eJournalCode), 'une pièce de ce journal compte aussi');

		$this->assertPosted('doUpdateDocumentNumberAuto', $eJournalCode, ['documentNumberAuto' => '']);

		$this->assertEquals([TRUE, FALSE], $this->getSettings($eJournalCode), 'il ne l\'est plus');
		$this->assertEquals(NULL, $this->getNextDocument($eJournalCode), 'la saisie ne propose plus rien');
		$this->assertEquals([...$logs, $eJournalCode['id'].' documentNumberAuto', $eJournalCode['id'].' documentNumberAuto'], $this->getLogs(), 'le journal garde les deux changements');

	}

	private function assertPosted(string $action, JournalCode $eJournalCode, array $input): void {

		$thrown = $this->post($action, $eJournalCode, $input);

		$this->assertTrue($thrown instanceof \ReloadAction, $action.' '.json_encode($input).' passe ('.$this->describeThrown($thrown).')');

	}

	private function post(string $action, JournalCode $eJournalCode, array $input): \Throwable {

		return $this->replayPage('journal/journalCode', '/@/journal/journalCode:'.$action, 'POST', $this->getUser(), [
			'structure' => (string)static::STRUCTURE,
			'id' => (string)$eJournalCode['id'],
		] + $input);

	}

	private function getUser(): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f5.admin@example.org')
			->get();

	}

	/** @return JournalCode[] Deux journaux personnalisés, ni extournables ni de bilan, affichés et sans numéro automatique */
	private function createJournals(): array {

		$codes = [];

		foreach(range(0, 99) as $index) {

			$code = 'ZP'.str_pad((string)$index, 2, '0', STR_PAD_LEFT);

			if(JournalCode::model()->whereCode($code)->exists() === FALSE) {
				$codes[] = $code;
			}

		}

		return array_map(function(string $code): JournalCode {

			// Sans build() : il refuse un code déjà pris et un libellé que le FEC n'admet pas, or le code vient d'être cherché
			// libre et le nom n'a que des lettres et des chiffres
			$eJournalCode = new JournalCode([
				'code' => $code,
				'name' => 'Journal du test '.$code,
				'isCustom' => TRUE,
				'isReversable' => FALSE,
				'isBilan' => FALSE,
				'isDisplayed' => TRUE,
				'documentNumberAuto' => FALSE,
			]);

			JournalCodeLib::create($eJournalCode);

			return $eJournalCode;

		}, array_slice($codes, 0, 2));

	}

	private function createOperation(JournalCode $eJournalCode, ?string $document = NULL, string $year = '2026'): void {

		$eFinancialYear = $this->financialYearByYear($year);

		OperationLib::createFromValues([
			'financialYear' => $eFinancialYear['id'],
			'journalCode' => $eJournalCode['id'],
			'hash' => OperationLib::generateHash(JournalSetting::HASH_LETTER_WRITE),
			'accountNumber' => '607',
			'accountLabel' => '60700000',
			'date' => $eFinancialYear['endDate'],
			'paymentDate' => NULL,
			'description' => 'Charge à contre-passer',
			'document' => $document ?? $eJournalCode['code'],
			'amount' => 33.33,
			'type' => Operation::DEBIT,
			'vatRate' => 0,
		]);

	}

	/** Extournable, puis de bilan, relus en base. */
	private function getNature(JournalCode $eJournalCode): array {

		$eJournalCodeRead = JournalCode::model()
			->select(['isReversable', 'isBilan'])
			->whereId($eJournalCode['id'])
			->get();

		return [$eJournalCodeRead['isReversable'], $eJournalCodeRead['isBilan']];

	}

	/** Affiché, puis à numéros automatiques, relus en base. */
	private function getSettings(JournalCode $eJournalCode): array {

		$eJournalCodeRead = JournalCode::model()
			->select(['isDisplayed', 'documentNumberAuto'])
			->whereId($eJournalCode['id'])
			->get();

		return [$eJournalCodeRead['isDisplayed'], $eJournalCodeRead['documentNumberAuto']];

	}

	/** Les réglages changés, au journal des événements, du plus ancien au plus récent : le journal et ses propriétés. */
	private function getLogs(): array {

		return \securing\Log::model()
			->select(['data'])
			->whereEvent(\securing\LogSetting::EVENT_JOURNAL_CODE_UPDATE)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\securing\Log $eLog) => $eLog['data']['journalCode']['id'].' '.implode(' ', $eLog['data']['properties']));

	}

	/** Les journaux qui ont leur onglet au livre-journal ouvert sur « Général », dans l'ordre de l'écran. */
	private function getTabs(): array {

		$eStructure = \structure\StructureLib::getById(static::STRUCTURE);
		$eStructure['eFinancialYear'] = $this->financialYearByYear('2026');

		$html = new JournalUi()->getJournalTabs($eStructure, new \Search(), NULL, JournalCodeLib::deferred(), TRUE);

		preg_match_all('/data-tab="journal-(\d+)"/', $html, $matches);

		return array_map(intval(...), $matches[1]);

	}

	/** Le numéro de pièce que la page de saisie propose, ouverte sur ce journal en 2026, l'exercice choisi en mémoire seulement. */
	private function getNextDocument(JournalCode $eJournalCode): ?int {

		$eUser = $this->getUser();

		$viewsCached = new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached');
		$viewsCachedInitial = $viewsCached->getValue();
		$viewsCached->setValue(NULL, ['structure-member-view-'.static::STRUCTURE.'-'.$eUser['id'] => ['viewAccountingYear' => $this->financialYearByYear('2026')['id']]] + $viewsCachedInitial);

		try {

			$thrown = $this->replayPage('journal/operation', 'create', 'GET', $eUser, [
				'structure' => (string)static::STRUCTURE,
				'journalCode' => (string)$eJournalCode['id'],
			]);

		} finally {
			$viewsCached->setValue(NULL, $viewsCachedInitial);
		}

		$this->assertTrue($thrown instanceof \ViewAction, 'la page de saisie s\'ouvre ('.$this->describeThrown($thrown).')');

		return ($thrown instanceof \ViewAction) ? new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->nextDocument : NULL;

	}

	/** Ce que l'ouverture de 2027 contre-passe de 2026 : les écritures à passer, par code de journal extournable. */
	private function getReversed(): array {

		[$cJournalCode, $ccOperation] = \financialYear\OpeningLib::getReversableData($this->financialYearByYear('2026'), $this->financialYearByYear('2027'), '');

		$codes = $cJournalCode->makeArray(function(JournalCode $eJournalCode, ?int &$key): string {

			$key = $eJournalCode['id'];

			return $eJournalCode['code'];

		});

		$reversed = [];

		foreach($ccOperation as $journalCodeId => $cOperation) {
			$reversed[$codes[$journalCodeId]] = $cOperation->makeArray(fn(Operation $eOperation) => $eOperation['accountLabel'].' '.$eOperation['type'].' '.$eOperation['amount']);
		}

		return $reversed;

	}

}
?>
