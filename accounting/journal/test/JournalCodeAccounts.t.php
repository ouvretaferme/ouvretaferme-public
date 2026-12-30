<?php
namespace journal;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les numéros de compte d'un journal, enregistrés par leur page (`journalCode:doAccounts`). L'envoi part des cases que
 * l'écran coche : celle qu'on coche rattache le compte, celle qu'on décoche le détache. Les comptes de l'autre journal et
 * ceux de l'autre exercice ouvert ne bougent pas, et le registre de sécurité compte les deux gestes. L'écran
 * (`journalCode:accounts`) propose les comptes du dernier exercice ouvert, et aucun quand tous sont clos. Un compte
 * masqué ou à deux chiffres n'y figure pas, et l'envoi ne touche pas à son journal.
 *
 * Le décor : F5, exercices 2026 et 2027 ouverts. Les journaux de test y sont créés dans la transaction.
 *
 * php framework/lime.php -e dev dev/test package=journal file=JournalCodeAccounts
 */
class JournalCodeAccountsTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	public function testAnUncheckedAccountLeavesTheJournal(): void {

		[$eJournalCode, $eJournalCodeOther] = $this->createJournals();
		[$first, $second, $third, $other] = $this->getFreeAccounts('2027', 4);

		$this->assertPosted($eJournalCode, [$first, $second]);
		$this->assertPosted($eJournalCodeOther, [$other]);

		$this->assertEquals([$first, $second], $this->getChecked($eJournalCode), 'l\'écran coche les deux comptes du journal');

		$logs = $this->getLogs();

		// Le premier est décoché, le second reste, le troisième est coché
		$this->assertPosted($eJournalCode, [$second, $third]);

		$this->assertEquals([NULL, $eJournalCode['id'], $eJournalCode['id'], $eJournalCodeOther['id']], $this->getJournals([$first, $second, $third, $other]), 'le compte décoché n\'a plus de journal, l\'autre journal garde le sien');
		$this->assertEquals([$second, $third], $this->getChecked($eJournalCode), 'l\'écran rouvert dit la même chose');
		$this->assertEquals([2, 1], $this->getCounts([$eJournalCode, $eJournalCodeOther]), 'la liste des journaux aussi');
		$this->assertEquals([...$logs, [$eJournalCode['id'], 1], [NULL, 1]], $this->getLogs(), 'le registre compte un compte rattaché et un compte détaché');

		// Le même envoi une seconde fois ne change rien
		$this->assertPosted($eJournalCode, [$second, $third]);

		$this->assertEquals([...$logs, [$eJournalCode['id'], 1], [NULL, 1]], $this->getLogs(), 'un envoi sans changement ne s\'inscrit pas au registre');

	}

	public function testAJournalCanLoseAllItsAccounts(): void {

		[$eJournalCode, $eJournalCodeOther] = $this->createJournals();
		[$first, $second, $other] = $this->getFreeAccounts('2027', 3);

		$this->assertPosted($eJournalCode, [$first, $second]);
		$this->assertPosted($eJournalCodeOther, [$other]);

		$logs = $this->getLogs();

		$this->assertPosted($eJournalCode, []);

		$this->assertEquals([NULL, NULL, $eJournalCodeOther['id']], $this->getJournals([$first, $second, $other]), 'toutes les cases décochées, le journal n\'a plus de compte');
		$this->assertEquals([...$logs, [NULL, 2]], $this->getLogs(), 'le registre compte deux comptes détachés');

	}

	public function testAnAccountTakenFromAnotherJournalChangesHands(): void {

		[$eJournalCode, $eJournalCodeOther] = $this->createJournals();
		[$first, $second] = $this->getFreeAccounts('2027', 2);

		$this->assertPosted($eJournalCodeOther, [$first, $second]);
		$this->assertPosted($eJournalCode, [$first]);

		$this->assertEquals([$eJournalCode['id'], $eJournalCodeOther['id']], $this->getJournals([$first, $second]), 'le compte coché change de journal, l\'autre y reste');

	}

	public function testTheAccountsOfTheOtherFinancialYearDoNotMove(): void {

		[$eJournalCode] = $this->createJournals();
		[$kept, $foreign] = $this->getFreeAccounts('2026', 2);
		[$first] = $this->getFreeAccounts('2027', 1);

		// Écrit en base, l'écran ne montrant que les comptes de 2027
		\account\Account::model()
			->whereId($kept)
			->update(['journalCode' => $eJournalCode]);

		$this->assertPosted($eJournalCode, [$first, $foreign]);

		$this->assertEquals([$eJournalCode['id'], NULL, $eJournalCode['id']], $this->getJournals([$kept, $foreign, $first]), 'un compte de 2026 n\'est ni détaché ni rattaché par l\'écran de 2027');

	}

	public function testTheScreenOffersTheAccountsOfTheLastOpenYear(): void {

		[$eJournalCode] = $this->createJournals();

		$expected = \account\Account::model()
			->select('id')
			->whereFinancialYear($this->financialYearByYear('2027'))
			->whereVisible(TRUE)
			->where('CHAR_LENGTH(class) > 2')
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getIds();

		$this->assertTrue(count($expected) > 0, 'l\'exercice 2027 a des comptes');
		$this->assertEquals($expected, $this->getOffered($eJournalCode), 'l\'écran propose les comptes de 2027 et eux seuls');

	}

	public function testAnAccountWithoutChoiceKeepsItsJournal(): void {

		[$eJournalCode, $eJournalCodeOther] = $this->createJournals();
		[$shown, $hidden, $added] = $this->getFreeAccounts('2027', 3);

		$short = $this->getShortAccount('2027');

		$this->assertPosted($eJournalCode, [$shown, $hidden]);

		// Sans build() : la fiche d'un compte ne pose ni un compte masqué rattaché à un journal, ni le journal d'un compte à
		// deux chiffres, que le plan de la structure porte dès sa création
		\account\Account::model()
			->whereId($hidden)
			->update(['visible' => FALSE]);

		\account\Account::model()
			->whereId($short)
			->update(['journalCode' => $eJournalCode]);

		\account\AccountLib::emptyCache($this->eStructure, $this->financialYearByYear('2027'));

		$offered = $this->getOffered($eJournalCode);

		$this->assertTrue(in_array($shown, $offered), 'l\'écran propose le compte affiché');
		$this->assertFalse(in_array($hidden, $offered), 'il ne propose pas le compte masqué');
		$this->assertFalse(in_array($short, $offered), 'il ne propose pas le compte à deux chiffres');
		$this->assertEquals([$shown], $this->getChecked($eJournalCode), 'il ne coche que le compte affiché');
		$this->assertEquals([1], $this->getCounts([$eJournalCode]), 'la liste des journaux compte ce que l\'écran coche');

		$logs = $this->getLogs();

		// Le compte affiché laisse sa place à un autre
		$this->assertPosted($eJournalCode, [$added]);

		$this->assertEquals([NULL, $eJournalCode['id'], $eJournalCode['id'], $eJournalCode['id']], $this->getJournals([$shown, $hidden, $short, $added]), 'les deux comptes que l\'écran ne montre pas gardent leur journal');
		$this->assertEquals([...$logs, [$eJournalCode['id'], 1], [NULL, 1]], $this->getLogs(), 'le registre ne compte que les deux comptes de l\'écran');

		// Un envoi écrit à la main ne les déplace pas non plus
		$this->assertPosted($eJournalCodeOther, [$hidden, $short]);

		$this->assertEquals([$eJournalCode['id'], $eJournalCode['id']], $this->getJournals([$hidden, $short]), 'un autre journal ne les prend pas');

	}

	public function testWithoutOpenYearTheScreenOffersNoAccount(): void {

		[$eJournalCode] = $this->createJournals();

		// Sans build() : le décor pose l'état d'une structure dont tous les exercices sont clos, sans rejouer la clôture
		\financialYear\FinancialYear::model()
			->whereStatus(\financialYear\FinancialYear::OPEN)
			->update(['status' => \financialYear\FinancialYear::CLOSE]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$cGenericAccount = \account\AccountLib::askAll();

		$this->assertTrue($cGenericAccount->notEmpty(), 'le plan générique, lui, a des comptes');
		$this->assertEquals([], $this->getOffered($eJournalCode), 'sans exercice ouvert, l\'écran ne propose pas ceux du plan générique');

	}

	private function assertPosted(JournalCode $eJournalCode, array $accounts): void {

		$thrown = $this->replayPage('journal/journalCode', '/@/journal/journalCode:doAccounts', 'POST', $this->getUser(), [
			'structure' => (string)static::STRUCTURE,
			'id' => (string)$eJournalCode['id'],
		] + ($accounts === [] ? [] : ['account' => array_map(strval(...), $accounts)]));

		$this->assertTrue($thrown instanceof \ReloadAction, count($accounts).' comptes enregistrés ('.$this->describeThrown($thrown).')');

	}

	private function getUser(): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f5.admin@example.org')
			->get();

	}

	/** @return JournalCode[] Deux journaux personnalisés sans compte */
	private function createJournals(): array {

		$codes = array_values(array_filter(
			array_map(fn(int $index) => 'ZA'.str_pad((string)$index, 2, '0', STR_PAD_LEFT), range(0, 99)),
			fn(string $code) => JournalCode::model()->whereCode($code)->exists() === FALSE
		));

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

	/** @return int[] Des comptes de l'exercice qui n'ont aucun journal, dans l'ordre de l'écran */
	private function getFreeAccounts(string $year, int $number): array {

		$accounts = \account\Account::model()
			->select('id')
			->whereFinancialYear($this->financialYearByYear($year))
			->whereJournalCode(NULL)
			->whereVisible(TRUE)
			->where('CHAR_LENGTH(class) > 2')
			->sort(['class' => SORT_ASC])
			->getCollection(0, $number)
			->getIds();

		$this->assertEquals($number, count($accounts), 'le décor a '.$number.' comptes sans journal en '.$year);

		return $accounts;

	}

	private function getShortAccount(string $year): int {

		$eAccount = \account\Account::model()
			->select('id')
			->whereFinancialYear($this->financialYearByYear($year))
			->whereVisible(TRUE)
			->where('CHAR_LENGTH(class) = 2')
			->sort(['class' => SORT_ASC])
			->get();

		$this->assertDecorPresent($eAccount->notEmpty(), 'un compte à deux chiffres en '.$year);

		return $eAccount['id'];

	}

	/** @return int[] Les comptes que la page du journal donne à son écran, par identifiant croissant */
	private function getOffered(JournalCode $eJournalCode): array {

		$thrown = $this->replayPage('journal/journalCode', '/@/journal/journalCode:accounts', 'GET', $this->getUser(), [
			'structure' => (string)static::STRUCTURE,
			'id' => (string)$eJournalCode['id'],
		]);

		$this->assertTrue($thrown instanceof \ViewAction, 'la page des comptes s\'ouvre ('.$this->describeThrown($thrown).')');

		$accounts = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->cAccount->getIds();

		sort($accounts);

		return $accounts;

	}

	/** @return int[] Les comptes que l'écran du journal coche */
	private function getChecked(JournalCode $eJournalCode): array {

		$panel = new JournalCodeUi()->accounts(\structure\StructureLib::getById(static::STRUCTURE), $eJournalCode, JournalCodeLib::getAccounts());

		preg_match_all('/<input[^>]*name="account\[\]"[^>]*>/', $panel->body, $matches);

		$checked = array_filter($matches[0], fn(string $input) => preg_match('/\schecked(\s|=|\/|>)/', $input) === 1);

		return array_values(array_map(fn(string $input) => (int)preg_replace('/.*\svalue="(\d+)".*/s', '$1', $input), $checked));

	}

	/** @return array<int|null> Le journal de chaque compte, relu en base */
	private function getJournals(array $accounts): array {

		$cAccount = \account\Account::model()
			->select(['id', 'journalCode'])
			->whereId('IN', $accounts)
			->getCollection(index: 'id');

		return array_map(fn(int $id) => $cAccount[$id]['journalCode']['id'] ?? NULL, $accounts);

	}

	/** @return int[] Le nombre de comptes que la liste des journaux affiche pour chacun */
	private function getCounts(array $journals): array {

		$cJournalCode = new \Collection($journals);

		JournalCodeLib::countAccountsByJournalCode($cJournalCode);

		return $cJournalCode->getColumn('accounts');

	}

	/** @return array<array> Le journal et le nombre de comptes de chaque inscription au registre de sécurité */
	private function getLogs(): array {

		return \securing\Log::model()
			->select(['data'])
			->whereEvent(\securing\LogSetting::EVENT_ACCOUNT_JOURNAL_CODE)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\securing\Log $eLog) => [$eLog['data']['journalCode']['id'] ?? NULL, $eLog['data']['nAccount']]);

	}

}
?>
