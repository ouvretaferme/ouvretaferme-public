<?php
namespace account;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les comptes liés à un tiers, sur sa fiche : un par numéro.
 *
 * Le plan comptable se tient par exercice, et `AccountLib::create()` recopie un compte neuf, tiers compris, dans chaque
 * exercice qui suit. La fiche montrait donc le même numéro autant de fois qu'il y a d'exercices, et pouvait en donner
 * le libellé d'un exercice passé.
 *
 * Le décor porte quatre exercices, de 2024 à 2027, dont les identifiants ne suivent pas les dates : un tri par
 * identifiant à la place des dates se voit.
 *
 * Lancement : dev/test package=account file=AccountByThirdParty
 */
class AccountByThirdPartyTest extends AccountingTest {

	use \structure\PageReplayFixture;

	private const array YEARS = ['2024', '2025', '2026', '2027'];

	private \thirdParty\ThirdParty $eThirdParty;

	public function setUp(): void {

		parent::setUp();

		$this->eThirdParty = $this->createThirdParty();

	}

	public function tearDown(): void {

		foreach(self::YEARS as $year) {
			AccountLib::emptyCache($this->eStructure, $this->financialYearByYear($year));
		}

		parent::tearDown();

	}

	public function testANumberIsGivenOnce(): void {

		$this->createAccount('4551901', '2024');
		$this->createAccount('4551902', '2024');

		$this->assertEquals(8, Account::model()->whereThirdParty($this->eThirdParty)->count(), 'chaque exercice porte sa ligne des deux comptes');

		$this->assertEquals(
			['4551901' => 'Compte 4551901 en 2026', '4551902' => 'Compte 4551902 en 2026'],
			$this->getDescriptions('2026'),
			'un compte par numéro, au libellé de l\'exercice affiché'
		);

		$this->assertEquals(
			['4551901' => 'Compte 4551901 en 2024', '4551902' => 'Compte 4551902 en 2024'],
			$this->getDescriptions('2024'),
			'un exercice clos rend les siens'
		);

	}

	/** Le numéro absent du plan affiché reste sur la fiche, et c'est le plus récent des autres exercices qui le nomme. */
	public function testANumberMissingFromTheYearIsGivenByTheLatest(): void {

		$this->createAccount('4551901', '2024');
		$this->createAccount('4551902', '2024');

		$this->deleteAccount('4551901', '2027');

		$this->assertEquals(
			['4551901' => 'Compte 4551901 en 2026', '4551902' => 'Compte 4551902 en 2027'],
			$this->getDescriptions('2027')
		);

	}

	public function testTheAccountOfAnotherThirdPartyIsLeftOut(): void {

		$this->createAccount('4551901', '2024');

		$eThirdPartyOther = $this->createThirdParty();
		$this->createAccount('4551903', '2024', $eThirdPartyOther);

		$this->assertEquals(['4551901'], array_map(strval(...), array_keys($this->getDescriptions('2026'))));
		$this->assertEquals(['4551903'], array_map(strval(...), array_keys($this->getDescriptions('2026', $eThirdPartyOther))), 'l\'autre tiers a bien le sien');

	}

	/** La fiche lit l'exercice que la personne regarde, qui n'est pas ici le plus récent. */
	public function testThePageReadsTheYearDisplayed(): void {

		$this->createAccount('4551901', '2024');

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::AUTHOR)
			->get();

		$data = new \stdClass();

		// L'exercice regardé, posé en mémoire : la page l'écrirait sinon sur le compte du décor
		$viewsCached = new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached');
		$viewsCachedInitial = $viewsCached->getValue();
		$viewsCached->setValue(NULL, ['structure-member-view-'.static::STRUCTURE.'-'.$eUser['id'] => ['viewAccountingYear' => $this->financialYearByYear('2025')['id']]]);

		try {
			$thrown = $this->replayPage('thirdParty/index', 'view', 'GET', $eUser, ['structure' => (string)static::STRUCTURE, 'id' => (string)$this->eThirdParty['id']], data: $data);
		} finally {
			$viewsCached->setValue(NULL, $viewsCachedInitial);
		}

		$this->assertTrue($thrown instanceof \ViewAction, 'la fiche s\'ouvre ('.$this->describeThrown($thrown).')');
		$this->assertTrue($data->eStructure['eFinancialYear']->is($this->financialYearByYear('2025')), 'sur l\'exercice 2025');
		$this->assertEquals(['Compte 4551901 en 2025'], array_values($this->describe($this->getElementReplayed()['cAccount'])), 'un seul compte, celui de 2025');

	}

	private function getDescriptions(string $year, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty()): array {
		return $this->describe(AccountLib::getByThirdParty($eThirdParty->empty() ? $this->eThirdParty : $eThirdParty, $this->financialYearByYear($year)));
	}

	private function describe(\Collection $cAccount): array {

		$descriptions = [];

		foreach($cAccount as $eAccount) {

			$this->assertFalse(array_key_exists($eAccount['class'], $descriptions), 'le numéro '.$eAccount['class'].' n\'est donné qu\'une fois');

			$descriptions[$eAccount['class']] = $eAccount['description'];

		}

		return $descriptions;

	}

	/** Un compte ouvert dans un exercice, que le Lib recopie dans les suivants, puis renommé dans chacun. */
	private function createAccount(string $class, string $year, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty()): void {

		AccountLib::create(new Account([
			'financialYear' => $this->financialYearByYear($year),
			'class' => $class,
			'description' => 'Compte '.$class,
			'thirdParty' => $eThirdParty->empty() ? $this->eThirdParty : $eThirdParty,
			'visible' => TRUE,
			'status' => Account::ACTIVE,
			// SPECIAL(user) ne se peuple pas hors session web
			'createdBy' => \user\User::model()->select(['id'])->sort(['id' => SORT_ASC])->get(),
		]));

		foreach(self::YEARS as $yearCopied) {

			Account::model()
				->whereClass($class)
				->whereFinancialYear($this->financialYearByYear($yearCopied))
				->update(['description' => 'Compte '.$class.' en '.$yearCopied]);

		}

	}

	private function deleteAccount(string $class, string $year): void {

		$deleted = Account::model()
			->whereClass($class)
			->whereFinancialYear($this->financialYearByYear($year))
			->delete();

		$this->assertEquals(1, $deleted, 'le compte '.$class.' quitte le plan de '.$year);

	}

	private function createThirdParty(): \thirdParty\ThirdParty {

		$eThirdParty = new \thirdParty\ThirdParty();

		$fw = new \FailWatch();

		$eThirdParty->build(\thirdParty\ThirdPartyLib::getPropertiesCreate(), ['name' => 'Associé du décor '.uniqid()]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('tiers du décor refusé : '.json_encode($fw->get())));

		\thirdParty\ThirdPartyLib::create($eThirdParty);

		return $eThirdParty;

	}

}
