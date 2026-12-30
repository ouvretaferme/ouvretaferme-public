<?php
namespace payment;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les modes de règlement d'une structure au téléphone. Chaque rang ouvre la modification de son mode, garde son
 * interrupteur, son compte et sa corbeille, et ne dit que ce qui le distingue des autres. Le panneau de modification
 * nomme le mode qu'il modifie.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`), sauf ce que le bureau garde. Le rendu à 360 px se juge
 * dans Chrome. Les modes sont écrits à la main : aucune base n'est lue. L'offre d'un TPE n'est pas jouée, elle dépend du
 * prestataire installé.
 *
 * Lancement : dev/test package=payment file=PhoneMethod
 */
class PhoneMethodTest extends \Test {

	use \main\PhoneFixture;

	/** Une structure du décor, citée par les adresses attendues et jamais lue. */
	private const int STRUCTURE = \structure\FixtureLib::F1;

	/** Chaque geste vise le mode de son rang, et le rang s'ouvre sur la modification, sans la roue du bureau. */
	public function testEachRowKeepsItsGestures(): void {

		$account = \structure\StructureUi::urlPaymentStripe($this->getStructure(TRUE));

		$this->assertEquals([
			'Carte bancaire' => [['/payment/method:update?id=11'], [['/payment/method:doUpdateStatus', '11', Method::INACTIVE]]],
			'Carte bancaire par Stripe' => [[$account, '/payment/method:update?id=12'], []],
			'Chèque' => [['/payment/method:update?id=13'], [['/payment/method:doUpdateStatus', '13', Method::ACTIVE]]],
			'Monnaie locale' => [['/payment/method:update?id=14'], [['/payment/method:doUpdateStatus', '14', Method::INACTIVE], ['/payment/method:doDelete', '14', NULL]]],
			'Troc' => [['/payment/method:update?id=15'], [['/payment/method:doUpdateStatus', '15', Method::INACTIVE]]],
		], array_map(fn(\Dom\Element $row) => [
			array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($row->querySelectorAll('a[href]'))),
			array_map(fn(\Dom\Element $link) => array_map($link->getAttribute(...), ['data-ajax', 'post-id', 'post-status']), iterator_to_array($row->querySelectorAll('[data-ajax]'))),
		], $this->getRows($this->getPhoneDocument($this->getManage(TRUE)))), 'les liens puis les envois de chaque mode');

	}

	/** L'intitulé d'une colonne du bureau ne se lit pas comme l'état d'un mode, et un mode fourni ne le dit pas. */
	public function testRowSaysOnlyWhatSetsItApart(): void {

		$document = $this->getPhoneDocument($this->getManage(TRUE));

		$this->assertEquals([
			'Carte bancaire' => ['Carte bancaire'],
			'Carte bancaire par Stripe' => ['Carte bancaire par Stripe', 'Compte non relié'],
			'Chèque' => ['Chèque', 'Professionnels seulement · Uniquement pour Épicerie zz · Pas pour Cantine zz'],
			'Monnaie locale' => ['Monnaie locale', 'Particuliers seulement · Personnalisé'],
			'Troc' => ['Troc', 'Personnalisé'],
		], array_map($this->getTexts(...), $this->getRows($document)), 'ce que chaque rang écrit, dans l\'ordre');

		$this->assertEquals([], $this->getPhoneHead($document), 'aucune tête au-dessus des rangs');
		$this->assertEquals([], array_values(array_filter(array_map(fn(\Dom\Element $cell) => $cell->getAttribute('data-label'), iterator_to_array($document->querySelectorAll('[data-label]'))))), 'ni imprimée devant une valeur');

	}

	/** Le bureau garde ses intitulés, l'origine de chaque mode et sa roue. */
	public function testDesktopKeepsItsColumns(): void {

		$document = $this->getDesktopDocument($this->getManage(TRUE));

		$this->assertEquals(['Nom', 'Activé', 'Nom', 'Activé'], $this->getPhoneHead($document));

		$this->assertEquals([
			'Carte bancaire' => ['Fourni par défaut', '/payment/method:update?id=11'],
			'Carte bancaire par Stripe' => ['Fourni par défaut', '/payment/method:update?id=12'],
			'Chèque' => ['Fourni par défaut', '/payment/method:update?id=13'],
			'Monnaie locale' => ['Personnalisé', '/payment/method:update?id=14'],
			'Troc' => ['Personnalisé', '/payment/method:update?id=15'],
		], array_map(fn(\Dom\Element $row) => [
			$this->getPhoneText($row->querySelector('td:nth-child(2)')),
			implode(', ', array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($row->querySelectorAll('td:last-child a[href]')))),
		], $this->getRows($document)));

	}

	/**
	 * Le rang d'un mode qu'on ne peut pas écrire ne s'ouvre pas, et son interrupteur n'envoie rien. Deux rangs ne sont pas
	 * lus, parce qu'ils gardent un geste qui ne dépend pas de ce droit à l'affichage : « Monnaie locale » sa corbeille, que
	 * la route refuse, et Stripe le lien vers son compte.
	 */
	public function testRowThatOpensNothingHasNoSign(): void {

		$rows = $this->getRows($this->getPhoneDocument($this->getManage(FALSE)));

		foreach(['Carte bancaire', 'Chèque', 'Troc'] as $name) {
			$this->assertEquals(0, $rows[$name]->querySelectorAll('a[href], [data-ajax="/payment/method:doUpdateStatus"], .asset-icon')->length, $name.' : aucun geste ni signe');
		}

	}

	/** Le panneau d'un mode fourni n'a pas de champ pour son nom : sa tête le dit. */
	public function testUpdatePanelNamesItsMethod(): void {

		foreach([
			'Carte bancaire' => $this->getMethod(11, MethodLib::CARD, 'Carte bancaire'),
			'Bons &amp; co' => $this->getMethod(14, NULL, 'Bons & co'),
		] as $name => $eMethod) {
			$this->assertEquals($name, new MethodUi()->update($eMethod)->subTitle, 'le panneau nomme son mode, échappé');
		}

	}

	/** Les rangs des deux sections, par le nom de leur mode. */
	private function getRows(\Dom\HTMLDocument $document): array {

		$rows = [];

		foreach($document->querySelectorAll('tbody > tr') as $row) {
			$rows[$this->getPhoneText($row->querySelector('.util-list-subject'))] = $row;
		}

		$this->assertEquals(5, count($rows), 'un rang par mode');

		return $rows;

	}

	/** Les textes d'un rang : ceux de sa première cellule, le nom et ce qui le précise, puis un par cellule qui en a un. */
	private function getTexts(\Dom\Element $row): array {
		return array_values(array_filter(array_map($this->getPhoneText(...), iterator_to_array($row->querySelectorAll('td:first-child > *, td:not(:first-child)'))), fn(string $text) => $text !== ''));
	}

	private function getManage(bool $canManage): string {

		$cMethod = new \Collection([
			11 => $this->getMethod(11, MethodLib::CARD, 'Carte bancaire', canManage: $canManage),
			12 => $this->getMethod(12, MethodLib::ONLINE_CARD, 'Carte bancaire par Stripe', ['statusUpdatable' => FALSE, 'partnerLinked' => FALSE], $canManage),
			13 => $this->getMethod(13, MethodLib::CHECK, 'Chèque', ['status' => Method::INACTIVE, 'customerType' => Method::PRO, 'limitCustomers' => [31], 'excludeCustomers' => [32]], $canManage),
			14 => $this->getMethod(14, NULL, 'Monnaie locale', ['customerType' => Method::PRIVATE], $canManage),
			15 => $this->getMethod(15, NULL, 'Troc', ['used' => TRUE], $canManage),
		]);

		$cCustomer = new \Collection([
			31 => new \selling\Customer(['id' => 31, 'name' => 'Épicerie zz']),
			32 => new \selling\Customer(['id' => 32, 'name' => 'Cantine zz']),
		]);

		return new MethodUi()->getManage($this->getStructure($canManage), NULL, $cMethod, $cCustomer, new \Collection());

	}

	private function getMethod(int $id, ?string $fqn, string $name, array $properties = [], bool $canManage = TRUE): Method {

		return new Method($properties + [
			'id' => $id,
			'fqn' => $fqn,
			'name' => $name,
			'structure' => $this->getStructure($canManage),
			'cardProvider' => NULL,
			'cardProviderOther' => NULL,
			'phone' => NULL,
			'customerType' => Method::ALL,
			'limitCustomers' => [],
			'limitGroups' => [],
			'excludeCustomers' => [],
			'excludeGroups' => [],
			'status' => Method::ACTIVE,
			'statusUpdatable' => TRUE,
			'used' => FALSE,
		]);

	}

	/** Le droit se pose sans compte ni base : l'écran ne lit que `canManage()` et la nature de la structure. */
	private function getStructure(bool $canManage): \structure\Structure {

		$eStructure = new class(['id' => self::STRUCTURE, 'type' => \structure\Structure::PRODUCER, 'producerType' => NULL]) extends \structure\Structure {

			public bool $isManager = FALSE;

			public function canManage(): bool {
				return $this->isManager;
			}

		};

		$eStructure->isManager = $canManage;

		return $eStructure;

	}

}
?>
