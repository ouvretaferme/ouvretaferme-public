<?php
namespace design;

/**
 * Test-sentinelle : l'index par besoin en texte (`php framework/lime.php -e dev design/finder`) tient sous
 * `FinderLib::LIMIT` octets, donne une entrée à chaque fiche et à chaque section que cite l'index de la
 * page, et chaque entrée nomme son composant.
 *
 * Un agent lit cet index en entier avant d'écrire un écran, à la place de la vue agents de la page,
 * qu'aucun contexte ne tient. Rendu à chaque lecture depuis `DesignUi`, il ne peut pas retarder sur
 * une fiche ; ce qui peut arriver, c'est qu'il grossisse jusqu'à ne plus se lire d'un trait, ou qu'une
 * fiche rangée hors de toute famille, ou une ligne sans classe, n'y laisse aucune trace, et qu'une ligne
 * mène à une clé qu'aucune famille ne range ni aucune ancre ne pose : l'index lui fabrique alors une entrée
 * qui ne s'ouvre nulle part.
 *
 * La forme d'une entrée : une ligne de tête, le composant et ses fonctions séparés d'une virgule, une
 * fonction qui suit une fonction de la même classe sans sa classe, puis la clé de la section entre
 * crochets, et sous elle, en retrait d'une espace, « pour » et le besoin, « variantes » et leurs noms
 * séparés d'une virgule, « pas pour » où « > » mène de chaque besoin au voisin qui le sert. Aucune ligne
 * vide ne sépare deux entrées. Le fichier du produit qui pose le composant d'une section n'y figure pas :
 * `design/finder:screens` le rend à part, une rangée `[clé] package/Fichier +N` par section qu'un écran pose, et
 * l'en-tête de l'index le nomme. La sentinelle ne lit de cette forme que la clé entre crochets au bout de
 * la ligne de tête.
 *
 * Le poids se lit sur le texte rendu, comme `wc -c` le compte. Quand il dépasse, la fiche ou la ligne
 * qui vient de grossir se resserre, ou `FinderLib::NEEDS`, `VARIANTS` et `FUNCTIONS` baissent : la
 * limite ne monte pas, c'est elle qui fait l'index.
 *
 * Le poids se mesure sur l'index sans « vu dans » : `design/finder:screens` rend ces fichiers à part, une rangée par
 * section qu'un écran pose. La sentinelle prouve que FinderUi::getScreens() rend une rangée par section que
 * FinderLib::getScreens() trouve ; elle ne voit pas que la commande l'appelle, comme render() pour l'index.
 *
 * Ce qu'elle ne voit pas : qu'une entrée mène au bon composant pour un besoin donné, ce qui se mesure
 * en rejouant des recherches, et le fichier « vu dans », qui suit le produit à chaque lecture.
 *
 * Lancement : dev/test package=design file=FinderSentinel
 */
class FinderSentinelTest extends \dev\SentinelTest {

	public function testWeight(): void {

		$weight = self::getOverweight(self::render()[0]);

		$this->assertEquals(NULL, $weight, 'L\'index par besoin pèse '.$weight.' octets, au-delà des '.FinderLib::LIMIT.' qu\'un agent lit d\'un trait. Resserrer la fiche ou la ligne qui a grossi, ou baisser FinderLib::NEEDS, VARIANTS ou FUNCTIONS, sans monter la limite.');

	}

	public function testCoverage(): void {

		[$text] = self::render();

		$missing = self::getMissing($text, self::getExpectedSections());

		$this->assertEquals([], $missing, 'Sections sans entrée dans l\'index par besoin, à ranger dans les sections d\'une famille de DesignUi::families() : '.implode(', ', $missing));

	}

	public function testEveryRowLeadsToASection(): void {

		$dead = self::getDead(self::getExpectedSections(), self::getSections());

		$this->assertEquals([], $dead, 'Lignes de l\'index par besoin ou de « Lequel ? » qui mènent à une clé qu\'aucune famille de DesignUi::families() ne range et qu\'aucune ancre design-<clé> ne pose, l\'index leur fabrique une entrée qui ne s\'ouvre nulle part : '.implode(', ', $dead).'. Corriger la clé de la ligne, ranger la section dans sa famille, ou poser l\'ancre sur son titre.');

	}

	public function testComponent(): void {

		[, $entries] = self::render();

		$empty = self::getWithoutComponent($entries);

		$this->assertEquals([], $empty, 'Entrées de l\'index par besoin sans composant, la classe de la fiche ou des lignes qui les citent est vide : '.implode(', ', $empty));

	}

	public function testScreens(): void {

		[$text, $entries] = self::render();

		$screens = FinderLib::getScreens($entries);
		$rendered = new FinderUi()->getScreens($screens);

		$this->assertEquals([], self::getPrivate($text), 'L\'index lu en entier ne porte pas les fichiers du produit : design/finder:screens les rend.');
		$this->assertEquals(TRUE, count($screens) > 0, 'Aucune section n\'a de fichier du produit qui pose son composant : le calcul de FinderLib::getScreens() ne trouve plus rien.');
		$this->assertEquals(TRUE, str_contains($text, 'design/finder:screens'), 'L\'en-tête de l\'index ne nomme pas design/finder:screens, où le lecteur cherche l\'écran analogue.');

		$lines = array_slice(explode("\n", rtrim($rendered, "\n")), 1);
		$expected = [];

		foreach($screens as $section => $screen) {
			$expected[] = '['.$section.'] '.$screen['file'].(($screen['files'] > 1) ? ' +'.($screen['files'] - 1) : '');
		}

		$this->assertEquals($expected, $lines, 'design/finder:screens ne rend pas une rangée pour chaque section dont un écran du produit pose le composant.');
		$this->assertEquals([], self::getMissing($text, array_keys($screens)), 'design/finder:screens cite une clé que l\'index n\'ouvre pas.');

	}

	public function testRefusalsCanFail(): void {

		$this->assertEquals("Fichiers du produit, par section du design system\n[decks] selling/Sale.u.php +2\n[records] selling/Stall.u.php\n", new FinderUi()->getScreens(['decks' => ['file' => 'selling/Sale.u.php', 'files' => 3], 'records' => ['file' => 'selling/Stall.u.php', 'files' => 1]]), 'un fichier se rend après la clé, « +N » compte les autres');

		$this->assertEquals(FinderLib::LIMIT + 1, self::getOverweight(str_repeat('a', FinderLib::LIMIT + 1)), 'un octet de trop est refusé');
		$this->assertEquals(NULL, self::getOverweight(str_repeat('a', FinderLib::LIMIT)), 'la limite elle-même passe');
		// Deux octets par « é » : LIMIT + 1 octets en moitié moins de caractères.
		$this->assertEquals(FinderLib::LIMIT + 1, self::getOverweight(str_repeat('é', intdiv(FinderLib::LIMIT, 2)).'a'), 'le poids se compte en octets, pas en caractères');

		$text = "\nutil-deck [decks]\n pour Un objet d'une liste\n";
		$this->assertEquals(['records'], self::getMissing($text, ['decks', 'records']), 'une section sans entrée est nommée');
		$this->assertEquals(['deck'], self::getMissing($text, ['deck']), 'une clé qui n\'est qu\'un préfixe d\'une autre ne passe pas pour elle');

		$this->assertEquals(['ctaInexistante'], self::getDead(['decks', 'ctaInexistante'], ['decks', 'records']), 'une clé qu\'aucune famille ne range est nommée');
		$this->assertEquals([], self::getDead(['decks'], ['decks', 'records']), 'une clé rangée passe');

		$this->assertEquals(['.claude/'], self::getPrivate("Index\n Un besoin va dans .claude/design/besoins.md\n"), 'un chemin de .claude/ est nommé');
		$this->assertEquals(['vu dans'], self::getPrivate("util-deck [decks]\n vu dans selling/Sale.u.php +2\n"), 'une ligne « vu dans » est nommée');
		$this->assertEquals([], self::getPrivate("util-deck [decks]\n pour Un objet d'une liste\n"), 'une entrée sans eux passe');

		$this->assertEquals(['records'], self::getWithoutComponent([
			'decks' => ['section' => 'decks', 'component' => 'util-deck'],
			'records' => ['section' => 'records', 'component' => ' '],
		]), 'une entrée sans composant est nommée');

		$this->assertEquals(['util-main-grow'], FinderLib::getNames('body[data-template~="learning-public"] + util-main-grow'), 'un morceau d\'attribut n\'est pas un nom');
		$this->assertEquals(['util-card-action'], FinderLib::getVariants(['util-table', 'util-card-action'], 'util-card-stack', ['util-table' => TRUE, 'util-card-stack' => TRUE]), 'la tête d\'une autre entrée n\'est pas une variante');
		$this->assertEquals(['util-filter-b', 'util-filter-a', 'util-y', 'util-x'], FinderLib::getVariants(['util-y', 'util-filter-b', 'util-x', 'util-filter-a'], 'util-filter-options', []), 'la famille passe d\'abord, dans l\'ordre des lignes');

	}

	/**
	 * Le texte de l'index et ses entrées, montés comme la page `design/finder` les monte.
	 */
	private static function render(): array {

		$designUi = new DesignUi();

		$families = $designUi->families();
		$entries = FinderLib::getEntries($families, $designUi->getFinderRows(), $designUi->fiches());

		return [new FinderUi()->getText($families, $entries), $entries];

	}

	/**
	 * Ce que l'index lu en entier ne cite pas : `.claude/`, que l'export ne publie pas, et « vu dans », dont les
	 * fichiers nomment des packages non publiés.
	 */
	private static function getPrivate(string $text): array {
		// « vu dans » se cherche en ouverture de rangée, où l'index le pose, pas dans le texte d'un besoin.
		return array_keys(array_filter(['.claude/' => '.claude/', 'vu dans' => "\n vu dans "], fn(string $needle) => str_contains($text, $needle)));
	}

	/**
	 * Les sections qui doivent avoir leur entrée : chaque fiche, et chaque section citée par l'index de
	 * la page ou par un « Lequel ? ».
	 */
	private static function getExpectedSections(): array {

		$designUi = new DesignUi();

		$sections = array_keys($designUi->fiches());

		foreach($designUi->getFinderRows() as $rows) {
			array_push($sections, ...array_column($rows, 2));
		}

		foreach($designUi->families() as $family) {
			array_push($sections, ...array_column($family['which'], 2));
		}

		return array_values(array_unique($sections));

	}

	/**
	 * Les clés que la page sait ouvrir : les sections que range une famille, et les ancres
	 * `design-<clé>` posées dans une section, qu'une ligne peut viser plus bas que sa tête.
	 */
	private static function getSections(): array {

		$sections = [];

		foreach(new DesignUi()->families() as $family) {
			array_push($sections, ...$family['sections']);
		}

		foreach(glob(__DIR__.'/../ui/*.u.php') as $file) {
			preg_match_all('/id="design-([A-Za-z0-9-]+)"/', file_get_contents($file), $matches);
			array_push($sections, ...$matches[1]);
		}

		return $sections;

	}

	private static function getDead(array $expected, array $sections): array {
		return array_values(array_diff($expected, $sections));
	}

	private static function getOverweight(string $text): ?int {
		return (strlen($text) > FinderLib::LIMIT) ? strlen($text) : NULL;
	}

	/**
	 * Une entrée se reconnaît à sa clé entre crochets au bout de sa ligne de tête.
	 */
	private static function getMissing(string $text, array $sections): array {
		return array_values(array_filter($sections, fn(string $section) => str_contains($text, ' ['.$section.']'."\n") === FALSE));
	}

	private static function getWithoutComponent(array $entries): array {
		return array_values(array_map(fn(array $entry) => $entry['section'], array_filter($entries, fn(array $entry) => trim($entry['component']) === '')));
	}

}
?>
