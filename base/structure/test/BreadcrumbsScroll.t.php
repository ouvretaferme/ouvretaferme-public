<?php
namespace structure;

/**
 * La rangée du fil d'Ariane s'ouvre sur l'entrée de l'écran, centrée (`Structure.scrollBreadCrumbs()`). Seule la tablette
 * montre cette rangée : une page chargée au téléphone ou au bureau l'a sans largeur, et l'entrée se centre quand l'écran
 * tourne ou que la fenêtre change de taille.
 *
 * Le défilement joue dans node l'`onrender` que `MenuUi` pose sur la rangée, avec le script de la structure, sur une rangée
 * factice qui défile dans les bornes de son contenu, comme celle du navigateur. Node n'a pas de `ResizeObserver` : sa
 * doublure prévient à l'observation d'une rangée qui a une largeur, puis à chaque changement de celle-ci. La place de la
 * rangée à côté de son icône est dans la feuille (`template-structure.css`) et se juge dans Chrome.
 *
 * Lancement : dev/test package=structure file=BreadcrumbsScroll
 */
class BreadcrumbsScrollTest extends \Test {

	// En pixels, le bord gauche de la rangée et ce que demandent les neuf entrées de « Vente »
	const LEFT = 61;
	const CONTENT = 768;

	// En pixels, l'écart d'une entrée au début du contenu et sa largeur
	const FIRST = [0, 62];
	const MIDDLE = [348, 87];
	const LAST = [622, 146];

	const ROW = '//div[contains(concat(" ", @class, " "), " structure-breadcrumbs-categories ")]';

	private \DOMXPath $menu;

	/** La rangée des paramètres d'une structure du décor, telle que le menu la rend sur l'écran de son profil. */
	public function setUp(): void {

		parent::setUp();

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="utf-8"?>'.new MenuUi()->getBreadcrumbs(StructureLib::getById(FixtureLib::F1), 'structure', 'profile'));

		$this->menu = new \DOMXPath($document);

	}

	public function testRowCallsTheScript(): void {

		$this->assertTrue($this->getOnRender() !== '', 'la rangée appelle le script à son rendu : sans cela, elle reste à son début, et l\'entrée de l\'écran peut être hors de vue');

		$selected = array_map(fn(\DOMElement $entry) => $entry->getAttribute('data-sub-nav'), iterator_to_array($this->menu->query(self::ROW.'/a[contains(concat(" ", @class, " "), " selected ")]')));

		$this->assertEquals(['profile'], $selected, 'l\'entrée de l\'écran, et elle seule, porte la classe que le script cherche dans la rangée');

	}

	public function testShownAtOnce(): void {

		$this->assertEquals([48], $this->play(self::MIDDLE, [687]), 'une entrée du milieu est centrée : 348 - (687 - 87) / 2');
		$this->assertEquals([0], $this->play(self::FIRST, [687]), 'la première entrée laisse la rangée à son début');
		$this->assertEquals([81], $this->play(self::LAST, [687]), 'la dernière mène la rangée à sa fin : 768 - 687');

	}

	public function testShownLater(): void {

		$this->assertEquals([0, 48], $this->play(self::MIDDLE, [0, 687]), 'une page chargée sans la rangée centre l\'entrée quand la rangée parait');
		$this->assertEquals([0, 81], $this->play(self::LAST, [0, 687]), 'la dernière entrée, hors de vue sans cela, est amenée à l\'écran');

	}

	public function testWidthChanged(): void {

		$this->assertEquals([48, 31.5], $this->play(self::MIDDLE, [687, 720]), 'l\'entrée se centre de nouveau dans une rangée plus large : 348 - (720 - 87) / 2');
		$this->assertEquals([48, 81], $this->play(self::LAST, [720, 687]), 'la dernière entrée reste en vue dans une rangée plus étroite');

	}

	public function testNoEntryOpen(): void {

		$this->assertEquals([0, 0], $this->play(NULL, [0, 687]), 'un écran qui n\'ouvre aucune entrée laisse la rangée à son début');

	}

	/** Le code que le navigateur joue quand la rangée est rendue, vide si elle n'en porte pas. */
	private function getOnRender(): string {
		return $this->menu->evaluate('string('.self::ROW.'/@onrender)');
	}

	/**
	 * Le défilement de la rangée à chacune des largeurs qu'elle prend, la première étant celle de son rendu. Sur un échec
	 * de node, que `evalNode()` compte, il n'y en a aucun.
	 */
	private function play(?array $entry, array $widths): array {

		return $this->evalNode('
			const vm = require("vm");
			const source = require("fs").readFileSync('.json_encode(LIME_DIRECTORY.'/base/structure/static/js/structure.js').', "utf8");

			const widths = '.json_encode($widths).';
			const entry = '.json_encode($entry).';

			const box = (left, width) => ({left: left, width: width, right: left + width});

			const row = {
				width: widths[0],
				scrollLeft: 0,
				getBoundingClientRect: () => (row.width === 0) ? box(0, 0) : box('.self::LEFT.', row.width),
				scroll: left => { row.scrollLeft = (row.width === 0) ? 0 : Math.max(0, Math.min(left, '.self::CONTENT.' - row.width)); },
				qs: selector => (entry === null || selector !== ".selected") ? null : {
					getBoundingClientRect: () => (row.width === 0) ? box(0, 0) : box('.self::LEFT.' + entry[0] - row.scrollLeft, entry[1]),
				},
			};

			let notify = () => {};

			class ResizeObserver {
				constructor(callback) { this.callback = callback; }
				observe(node) {
					notify = this.callback;
					if(node.width > 0) {
						notify();
					}
				}
			}

			const context = vm.createContext({document: {addEventListener() {}, delegateEventListener() {}}, ResizeObserver, row});
			vm.runInContext(source + ";(function() {" + '.json_encode($this->getOnRender()).' + "}).call(row);", context);

			const scrolls = [row.scrollLeft];

			widths.slice(1).forEach(width => {
				row.width = width;
				row.scroll(row.scrollLeft);
				notify();
				scrolls.push(row.scrollLeft);
			});

			process.stdout.write(JSON.stringify(scrolls));
		') ?? [];

	}

}
