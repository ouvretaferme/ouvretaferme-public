<?php
namespace design;

/**
 * Test-sentinelle : une vignette s'écrit par `\main\DesignUi::getVignette()`, jamais par un `util-vignette` écrit à la
 * main dans un attribut class. La fonction pose la vignette autour de l'image puis du texte, la balise que nomme `$tag`,
 * la coupe d'une ellipse que pose `$truncate` et ses classes en plus.
 *
 * La page du design system est lue aussi, ses démonstrations passant par la fonction, et ses textes citent la classe
 * (« util-vignette pose une image à gauche et le texte à droite ») : le motif ne relève que la classe d'une valeur de
 * class, en tête de chaîne ou juste après `class="`, que seules d'autres classes précèdent et suivent, comme celui de
 * `CheckListSentinel`. Une classe passée comme valeur (`'util-vignette'` seule dans sa chaîne) est relevée aussi, et se
 * déclare. Un texte où la classe vient après moins de 60 caractères de mots, et que suivent jusqu'à sa fin des mots
 * sans accent ni ponctuation, se lit comme une valeur de class et se relève : une ponctuation ou une lettre accentuée
 * l'écarte.
 *
 * Le motif relève la classe nue et sa coupe `util-vignette-truncate`, écrites avec la classe ou seules : une coupe
 * passée à getVignette() par `$class` plutôt que par `$truncate` se relève donc aussi. `util-vignettes` et
 * `util-vignettes-stack`, qui rangent des vignettes à la suite ou les font se chevaucher, sont des conteneurs et
 * passent, comme leur variable (`--util-vignettes-stack-ring`) et un sélecteur (`.util-vignette`).
 *
 * La forme du relevé et ce qu'il ne voit pas sont dans `ComponentHandWrittenSentinelTest`. La vignette écrite dans une
 * chaîne de JavaScript lui échappe, comme une classe que plus de 59 caractères de classes précèdent dans sa valeur :
 * elles restent à la relecture.
 *
 * Une seconde règle garde l'écart entre l'image d'une vignette et son nom : un appel `*Ui::getVignette()` (produit,
 * espèce, utilisateur, catégorie, outil, profil), que suivent sur la même ligne des espaces, des espaces insécables
 * ou `&nbsp;`, refait à la main l'écart que `\main\DesignUi::getVignette()` pose par le gap de sa grille. Le nom passe
 * dans le contenu de la fonction, ou prend `ml-1` quand il ne peut pas l'être. Le relevé lit les fichiers `.u.php` et
 * `.v.php` ligne par ligne, et se déclare par fichier, en nombre d'appels, comme `HAND_WRITTEN` (`DECLARED_SPACE`) :
 * 7 appels dans 4 fichiers, comptés par le motif lui-même. Il ne voit pas un appel écrit sur plusieurs lignes, ni une
 * vignette suivie de son nom par une variable (`$h .= $vignette.' '`), ni un fichier qui n'est ni `.u.php` ni `.v.php` :
 * ils restent à la relecture.
 *
 * Lancement : dev/test package=design file=VignetteSentinel
 */
class VignetteSentinelTest extends ComponentHandWrittenSentinelTest {

	const RULE = 'vignetteHandWritten';

	const WORD = 'util-vignette';

	const PATTERN = '/(?:^[\'"]?|class=\\\\?["\'])(?:[\w\s-]{0,59}\s)?\Kutil-vignette(?:-truncate)?(?![\w-])(?=[\w\s-]*(?:\\\\?"|\\\\?\'(?=[\s>]|$)|$))/';

	const EXCLUDED = [
		'main/main/ui/Design.u.php',
	];

	const MESSAGE = 'vignette écrite à la main : passer par \\main\\DesignUi::getVignette(), ou déclarer dans HAND_WRITTEN, avec sa raison, une forme qu\'elle ne rend pas';

	const HAND_WRITTEN = [
		// La fiche des vignettes nomme la classe de son composant ('class' => 'util-vignette'), et celle des aperçus
		// la cite parmi ce qu'elle n'est pas, sans rendre de vignette
		'main/design/ui/Design.u.php' => 2,
	];

	const RULE_SPACE = 'vignetteSpace';

	/**
	 * Un appel `*Ui::getVignette(…)` aux parenthèses équilibrées, que suit une chaîne qui commence par des espaces, des
	 * U+00A0 ou `&nbsp;`. `\main\DesignUi::getVignette()` est la fonction qui pose le gap : elle ne se relève pas.
	 */
	const PATTERN_SPACE = '/(?<!Design)Ui::getVignette(\((?:[^()]|(?1))*\))\.\'(?:&nbsp;|[\x{a0} ])+/u';

	const MESSAGE_SPACE = 'vignette suivie d\'une espace (le nom passe dans le contenu de \\main\\DesignUi::getVignette(), dont le gap pose l\'écart ; ml-1 ne reste que là où le nom ne peut pas en être le contenu ; une forme que la fonction ne rend pas se déclare dans DECLARED_SPACE, avec sa raison)';

	/**
	 * L'existant, par fichier et en nombre d'appels, ne peut que baisser.
	 */
	const DECLARED_SPACE = [
		// Une vignette d'utilisateur, un fichier de comptabilité : un texte de droit s'y relit, d'où un lot à part
		'accounting/bank/ui/Annotation.u.php' => 1,
		// Un badge à image dans une pastille (btn-badge) : une forme du design system à trancher, dans le fichier de la communauté
		'community/forum/ui/Tag.u.php' => 1,
		// Les outils d'une intervention se suivent en ligne, à la suite de son complément (getTaskTools) : la vignette suit un
		// texte sur la même ligne
		'crop/series/ui/Task.u.php' => 1,
		// La page du design system montre ces écritures dans ses aperçus
		'main/design/ui/Design.u.php' => 4,
	];

	/**
	 * Le motif entre par la valeur de class : la classe qu'il relève commence après `\K`, et c'est là que le mot que le
	 * relevé cherche dans les fichiers doit commencer, comme le socle le veut d'une garde arrière.
	 */
	public function testWordFiltersForThePattern(): void {

		$class = strstr(static::PATTERN, '\K');

		$this->assertTrue($class !== FALSE and str_starts_with(substr($class, 2), static::WORD), 'accorder WORD ('.static::WORD.') au début de la classe que PATTERN relève après \K ('.static::PATTERN.'), sans quoi le relevé écarte les fichiers qui l\'écrivent');

	}

	public function init() {

		parent::init();

		foreach(\dev\SentinelLib::getFiles('.php') as $file => $path) {

			if(self::isPresentation($file) === FALSE) {
				continue;
			}

			$this->addFound(self::RULE_SPACE, $file, self::findSpace(explode("\n", file_get_contents($path))));

		}

	}

	/**
	 * Une ligne est relevée autant de fois que le motif y trouve d'appels fautifs.
	 *
	 * @param string[] $lines
	 * @return int[]
	 */
	private static function findSpace(array $lines): array {

		$found = [];

		foreach($lines as $position => $line) {

			$count = preg_match_all(self::PATTERN_SPACE, $line);

			for($i = 0; $i < $count; $i++) {
				$found[] = $position + 1;
			}

		}

		return $found;

	}

	public function testSpaceDetector(): void {

		$lines = [
			'$h .= \plant\PlantUi::getVignette($ePlant, \'2rem\').\' \'.encode($name);',
			'$h .= \product\ProductUi::getVignette($eProduct, \'2rem\', public: TRUE).\'  \';',
			'$h .= PlantUi::getVignette(new \plant\Plant([\'fqn\' => \'carotte\']), \'2rem\').\'&nbsp;&nbsp;\';',
			'$h .= \user\UserUi::getVignette($eUser, \'1.5rem\').\'' . "\u{a0}" . '\';',
			'$h .= \plant\PlantUi::getVignette($ePlant, \'2rem\').\'<span class="ml-1">\'.$name.\'</span>\';',
			'$h .= \main\DesignUi::getVignette(\'span\', $image, $content).\' \';',
			'$h .= \main\DesignUi::getVignette(\'span\', \plant\PlantUi::getVignette($ePlant, \'2rem\'), \'<span>\'.$name.\'</span>\');',
			'$image = \plant\PlantUi::getVignette($ePlant, \'2rem\'); $h .= $image.\' \';',
			'$h .= \plant\PlantUi::getVignette($ePlant, \'2rem\').\' \'.\product\ProductUi::getVignette($eProduct, \'2rem\').\' \';',
		];

		$this->assertEquals([1, 2, 3, 4, 9, 9], self::findSpace($lines));

	}

	public function testSpace(): void {
		$this->assertRatchet(self::RULE_SPACE, self::DECLARED_SPACE, self::MESSAGE_SPACE);
	}

	public function testDetector(): void {

		$this->assertEquals([2, 3, 4, 5, 6, 7, 8, 9, 10, 11], self::findLines(\dev\SentinelLib::getTokens(<<<'PHP'
			<?php
			$h = '<div class="util-vignette">';
			$h .= '<div class="util-vignette mb-1">';
			$h .= '<span class="util-vignette util-vignette-truncate">';
			$h .= '<a href="'.$url.'" class="util-card util-vignette">';
			$attributes = ['class' => 'util-vignette'];
			$h .= "<div class=\"util-vignette {$class}\">";
			$h .= '<div class="'.$class.' util-vignette">';
			$h .= '<div class="'.($network ? 'util-vignette' : 'community-member').'">';
			$h .= \main\DesignUi::getVignette('div', $image, $content, class: 'util-vignette-truncate');
			$h .= "<b class='util-vignette'>{$image}{$name}</b>";
			$h .= \main\DesignUi::getVignette('div', $image, $content, 'mb-1', truncate: TRUE);
			$h .= '<div class="util-vignettes mt-1">';
			$h .= '<span class="util-vignettes-stack util-vignettes-stack-start">';
			$h .= '<div class="util-deck-summary util-vignettes">';
			$t->qs('.util-vignette > .util-vignette-truncate');
			$style = '--util-vignettes-stack-ring: var(--background)';
			$index = ['DesignUi::getVignette(truncate: TRUE) + util-vignette + util-vignette-truncate'];
			$h .= s("util-vignette pose une image à gauche et le texte à droite, centrés l'un sur l'autre.");
			$h .= '<div class="util-vignetted">';
			// <div class="util-vignette">
			PHP), self::PATTERN));

	}

}
?>
