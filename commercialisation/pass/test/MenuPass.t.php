<?php
namespace pass;

/**
 * L'entrée « Abonnements » du menu : une fois les abonnements activés, elle va à qui ouvre le menu des ventes, sans marque.
 * Avant, ou hors des structures ouvertes, personne ne l'a, ni dans la colonne, ni dans le fil d'Ariane, ni dans le panneau du
 * téléphone, ni dans la recherche du menu. La page des abonnements et « Nouvelle offre », ouvertes par leur adresse,
 * s'affichent alors sans elle.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=pass file=MenuPass
 */
class MenuPassTest extends PassFixtureTest {

	const NAME = 'Abonnements';

	public function setUp(): void {

		parent::setUp();

		$this->setAdminOnline();

	}

	public function tearDown(): void {

		parent::tearDown();

		\structure\FeatureLib::forget($this->eStructure);

	}

	public function testClosedStructure(): void {

		foreach([TRUE => 'activés', FALSE => 'non activés'] as $value => $case) {

			$this->setContracts((bool)$value);

			$this->assertEquals([[], []], $this->readMenu(), 'hors des structures ouvertes, '.$case);

		}

	}

	public function testNotActivated(): void {

		$this->setContracts(FALSE);

		$this->assertEquals([[], []], $this->runOpen($this->readMenu(...)), 'l\'administrateur ne la voit pas');

		$this->runAsSeller(function(): void {
			$this->assertEquals([[], []], $this->runOpen($this->readMenu(...)), 'qui vend sans administrer non plus');
		});

	}

	public function testActivated(): void {

		$this->setContracts();

		$this->assertEquals([[self::NAME], [self::NAME]], $this->runOpen($this->readMenu(...)), 'l\'administrateur la voit sans marque');

		$this->runAsSeller(function(): void {
			$this->assertEquals([[self::NAME], [self::NAME]], $this->runOpen($this->readMenu(...)), 'qui vend aussi');
		});

	}

	/** Les deux écrans qu'une adresse gardée ou un produit ouvre avant l'activation : rien n'est choisi dans leur menu. */
	public function testScreensOpenWithoutTheEntry(): void {

		$screens = [
			'la page des abonnements' => ['pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id']]],
			'« Nouvelle offre »' => ['pass/offer', 'create', ['structure' => (string)$this->eStructure['id']]],
		];

		$this->setContracts(FALSE);

		foreach($screens as $case => [$page, $name, $input]) {

			[$html, $menu] = $this->openScreen($page, $name, 'arrival', $input);

			$this->findRendered($html, '[data-ajax="/pass/offer:doActivate"]');
			$this->assertEquals([[], []], $menu, $case.' : ni l\'entrée, ni une autre à sa place');

		}

		$this->setContracts();

		foreach($screens as $case => [$page, $name, $input]) {

			// Deux fois : le fil d'Ariane, puis le groupe des ventes
			$this->assertEquals([[self::NAME, self::NAME], ['pass', 'pass']], $this->openScreen($page, $name, $name, $input)[1], $case.' : témoin, activés, l\'entrée est là et choisie');

		}

	}

	/** La recherche du menu suit l'entrée, son nom sans marque. */
	public function testSearch(): void {

		$read = fn(): array => $this->runOpen(function(): array {

			$entries = new \structure\MenuUi()->getOpenEntries(\structure\StructureLib::getById($this->eStructure['id']));

			$this->assertTrue(in_array('product', array_column($entries, 'name'), TRUE), 'témoin : la recherche porte les produits');

			return array_column(array_filter($entries, fn(array $entry) => $entry['name'] === 'pass'), 'label');

		});

		$this->setContracts(FALSE);
		$this->assertEquals([], $read(), 'non activés');

		$this->setContracts();
		$this->assertEquals([self::NAME], $read(), 'activés');

	}

	/**
	 * Un écran que l'administrateur ouvre : son corps, puis, dans le menu que son gabarit demande, fil d'Ariane et panneau du
	 * téléphone compris, les entrées des abonnements et les entrées choisies.
	 *
	 * @return array{0: string, 1: array{0: list<string>, 1: list<string>}}
	 */
	private function openScreen(string $page, string $name, string $view, array $input): array {

		$action = $this->runOpen(fn() => $this->runPage($page, $name, 'GET', $input));
		[$data, $html, $template] = $this->renderAction($action, $page, $view);

		$sections = ['production', 'commercialisation', 'accounting', 'settings'];

		$document = self::parseRendered($this->runOpen(fn() => new \structure\MenuUi()->getMainTabs(
			$data->eStructure,
			$template->nav,
			$template->subNav,
			array_combine($sections, $sections),
			array_fill_keys($sections, '')
		)));

		$this->assertEquals(2, $document->querySelectorAll('[data-sub-nav="product"]')->length, 'témoin : le fil d\'Ariane et le groupe des ventes portent les produits');

		return [$html, [
			array_map(self::readLink(...), iterator_to_array($document->querySelectorAll('[data-sub-nav="pass"]'), FALSE)),
			array_map(fn(\Dom\Element $link) => $link->getAttribute('data-sub-nav'), iterator_to_array($document->querySelectorAll('[data-sub-nav].selected'), FALSE)),
		]];

	}

	/**
	 * Les entrées des abonnements dans la colonne, puis dans le fil d'Ariane, telles qu'elles se lisent.
	 *
	 * @return array{0: list<string>, 1: list<string>}
	 */
	private function readMenu(): array {

		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);
		$ui = new \structure\MenuUi();

		$menus = [
			$ui->getSellingMenu($eStructure, nav: 'selling', subNav: 'sale'),
			$ui->getBreadcrumbs($eStructure, 'selling', 'sale'),
		];

		return array_map(function(string $html): array {

			$document = self::parseRendered($html);

			$this->assertTrue($document->querySelector('[data-sub-nav="product"]') !== NULL, 'témoin : le menu porte les produits');

			return array_map(self::readLink(...), iterator_to_array($document->querySelectorAll('[data-sub-nav="pass"]'), FALSE));

		}, $menus);

	}

	private static function readLink(\Dom\Element $link): string {
		return trim(preg_replace('/\s+/u', ' ', self::readElement($link)));
	}

}
?>
