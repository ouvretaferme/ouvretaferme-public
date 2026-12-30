<?php
namespace financialYear;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La recherche d'un compte de stock à l'ouverture d'un exercice au réel qui suit un livre des recettes, et à
 * l'inventaire de clôture. Elle lisait l'exercice affiché : un livre affiché, aucun compte de stock n'était trouvé.
 *
 * La recherche est jouée par sa route, avec ce que le champ de l'écran envoie. Elle cherche par numéro : par nom, l'index
 * plein texte ne voit pas les comptes créés dans la transaction du test.
 *
 * Lancement : dev/test package=financialYear file=StockAccountSearch
 */
class StockAccountSearchTest extends EntryBalanceBookFixtureTest {

	use \structure\PageReplayFixture;

	/** Les comptes que seul l'exercice qui s'ouvre a. */
	const CLASS_NEXT = '31987';
	const CLASS_VARIATION_NEXT = '603987';

	private FinancialYear $eFinancialYearPrevious;
	private FinancialYear $eFinancialYearNext;

	/** Le livre affiché, puis l'exercice qui s'ouvre : les mêmes comptes, tous de l'exercice qui s'ouvre. */
	public function testAccountsOfTheOpenedYear(): void {

		$body = $this->getBody();

		$bookDisplayed = $this->search($this->eFinancialYearPrevious, $body + ['query' => '31']);
		$nextDisplayed = $this->search($this->eFinancialYearNext, $body + ['query' => '31']);

		$this->assertTrue(in_array(self::CLASS_NEXT, $bookDisplayed), 'le livre affiché : le compte de l\'exercice qui s\'ouvre est trouvé');
		$this->assertEquals($nextDisplayed, $bookDisplayed, 'la liste ne dépend pas de l\'exercice affiché');

		$cAccount = \account\Account::model()->select('financialYear')->whereId('IN', array_keys($bookDisplayed))->getCollection();

		$this->assertEquals([count($bookDisplayed), [$this->eFinancialYearNext['id']]], [$cAccount->count(), array_values(array_unique($cAccount->getColumnCollection('financialYear')->getIds()))], 'chaque compte trouvé est celui de l\'exercice qui s\'ouvre');

	}

	/** Seuls les comptes de stock sont proposés, sans leurs dépréciations. */
	public function testStockAccountsOnly(): void {

		$body = $this->getBody();

		$this->assertEquals([], $this->search($this->eFinancialYearPrevious, $body + ['query' => '39']), 'une dépréciation de stock n\'est pas proposée');
		$this->assertEquals([], $this->search($this->eFinancialYearPrevious, $body + ['query' => '512']), 'un compte de banque non plus');

	}

	/** À l'inventaire, le compte ajouté et les deux contreparties, le livre affiché. */
	public function testInventory(): void {

		$this->createDecor();

		$html = new InventoryUi()->index($this->eStructure, $this->eFinancialYearNext, ['31100000' => [
			'accountLabel' => '31100000',
			'description' => 'Engrais',
			'eAccount' => new \account\Account(),
			'eAccountVariation' => new \account\Account(),
			'eInventory' => new Inventory(),
			'current' => 600.0,
			'value' => NULL,
			'variationClass' => '603',
		]], []);

		foreach([
			['accountLabel', [], '31', self::CLASS_NEXT],
			['variationAccountLabel[31100000]', [], '603', self::CLASS_VARIATION_NEXT],
			// Le navigateur pose la famille de contrepartie au choix du compte de stock (inventory.js)
			['variationAccountLabel[new]', ['classPrefix' => '603'], '603', self::CLASS_VARIATION_NEXT],
		] as [$field, $added, $query, $class]) {

			$input = $this->readBody($html, $field) + $added + ['query' => $query];
			$bookDisplayed = $this->search($this->eFinancialYearPrevious, $input);

			$this->assertTrue(in_array($class, $bookDisplayed), $field.', le livre affiché : le compte de l\'exercice inventorié est trouvé');
			$this->assertEquals($this->search($this->eFinancialYearNext, $input), $bookDisplayed, $field.' : la liste ne dépend pas de l\'exercice affiché');

		}

	}

	/** Une date écrite à la main ne montre que la structure ouverte, à qui a le droit de la lire. */
	public function testDateFromTheBrowser(): void {

		$body = $this->getBody();

		$this->assertEquals('refus', $this->search($this->eFinancialYearPrevious, $body + ['query' => '31'], 'decor.f1.admin@example.org'), 'l\'administrateur d\'une autre structure est refusé');

		// Une année sans exercice dans la structure : le plan général, aucun compte de la structure
		$found = $this->search($this->eFinancialYearPrevious, ['date' => '1890-01-01', 'query' => self::CLASS_NEXT] + $body);
		$this->assertEquals([], $found, 'une date hors des exercices ne trouve aucun compte de la structure');

		$found = $this->search($this->eFinancialYearPrevious, ['date' => "x' OR '1'='1", 'query' => self::CLASS_NEXT] + $body);
		$this->assertEquals([], $found, 'une date qui n\'en est pas une est lue comme un texte');

	}

	/** Le livre clos, puis l'exercice qui s'ouvre, avec ses deux comptes à lui. */
	private function createDecor(): void {

		$this->setAdminOnline();

		[$this->eFinancialYearPrevious, $this->eFinancialYearNext] = $this->createYears(1980);

		foreach([self::CLASS_NEXT => 'Zzstock du décor', self::CLASS_VARIATION_NEXT => 'Variation du décor'] as $class => $description) {

			$eAccount = new \account\Account([
				'class' => (string)$class,
				'description' => $description,
				'visible' => TRUE,
				'custom' => TRUE,
				'status' => \account\Account::ACTIVE,
				'financialYear' => $this->eFinancialYearNext,
				'createdBy' => \user\ConnectionLib::getOnline(),
			]);

			\account\Account::model()->insert($eAccount);

		}

		$this->closePreviousYear($this->eFinancialYearPrevious);

	}

	/** Ce que le champ de l'écran d'ouverture envoie avec la recherche. */
	private function getBody(): array {

		$this->createDecor();

		$cOperation = OpeningLib::getRetainedEarningsToWrite($this->eFinancialYearPrevious, $this->eFinancialYearNext, '');
		$screen = EntryBalanceLib::getBookScreen($cOperation, $this->eFinancialYearPrevious, $this->eFinancialYearNext, EntryBalanceLib::getBookInput($cOperation));

		$html = new EntryBalanceUi()->getTable(new \util\FormUi(), $this->eFinancialYearNext, $this->eFinancialYearPrevious, $screen['groups'], $screen['totals'], 0.0, TRUE);

		return $this->readBody($html, 'account['.EntryBalanceLib::KEY_STOCK_NEW.']');

	}

	/** Ce que la recherche du champ `$name` envoie au serveur, lu à l'écran. */
	private function readBody(string $html, string $name): array {

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);

		foreach($document->querySelectorAll('[data-autocomplete-body]') as $field) {
			if($field->getAttribute('data-autocomplete-field') === $name) {
				return array_map(fn($value) => (string)$value, json_decode($field->getAttribute('data-autocomplete-body'), TRUE));
			}
		}

		throw new \Exception('Le champ '.$name.' n\'est pas à l\'écran.');

	}

	/** Les classes trouvées par identifiant, l'exercice `$eFinancialYear` affiché, ou « refus ». */
	private function search(FinancialYear $eFinancialYear, array $input, string $email = 'decor.f5.admin@example.org'): array|string {

		$eUser = \user\User::model()->select(\user\User::getSelection())->whereEmail($email)->get();

		$viewsCached = new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached');
		$initial = $viewsCached->getValue();
		$viewsCached->setValue(NULL, ['structure-member-view-'.static::STRUCTURE.'-'.$eUser['id'] => ['viewAccountingYear' => $eFinancialYear['id']]] + $initial);

		$data = new \stdClass();

		try {
			$thrown = $this->replayPage('account/index', 'query', 'POST', $eUser, ['structure' => (string)static::STRUCTURE] + $input, data: $data);
		} finally {
			$viewsCached->setValue(NULL, $initial);
		}

		if($thrown instanceof \ViewAction === FALSE) {

			// Une panne n'est pas un refus
			if($thrown instanceof \Action === FALSE) {
				throw $thrown;
			}

			return 'refus';

		}

		$classes = [];

		foreach($data->cAccount as $eAccount) {
			$classes[$eAccount['id']] = $eAccount['class'];
		}

		asort($classes);

		return $classes;

	}

}
?>
