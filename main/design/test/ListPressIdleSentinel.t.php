<?php
namespace design;

/**
 * Test-sentinelle : le rendu dit à la feuille du socle ce qu'elle lisait par `:has()` et ne lit plus.
 *
 * Tant qu'une case d'une liste à appui long est cochée, le rang sans case active passe sur un fond atténué. La règle
 * le cherchait par l'absence de case, ce qui faisait relire à Chrome tous les nœuds de la page à chaque case cochée ;
 * elle vise maintenant `util-list-press-idle`, que pose `\main\DesignUi::getListPressIdle()`. Une liste qui l'oublie ne
 * casse rien de visible sur ses rangs à case : son rang sans case reste du blanc des autres, et rien ne le signale.
 *
 * Trois règles :
 * - un fichier qui appelle `getListPress()`, hors de `mode: TRUE`, dont les rangs gardent leurs fonds, appelle
 *   `getListPressIdle()`, ou se déclare avec ce qui fait que chacun de ses rangs a sa case ;
 * - la classe ne s'écrit pas à la main : l'oubli de l'appel ne se verrait plus à la première règle ;
 * - la case qu'une cellule enveloppe, `<div>` autour de `getCheckbox()`, va dans une `util-table-stack-compact`. Dans
 *   une autre `util-table-stack`, dont le rang est une grille au téléphone, le sujet qui la suit ne prendrait plus toute
 *   la largeur. Un fichier qui a une case enveloppée et une liste d'une autre forme se déclare, avec la liste où est sa
 *   case.
 *
 * Elle ne compte pas les rangs : dans un fichier qui appelle `getListPressIdle()` une fois, un rang oublié passe, un
 * total, un bandeau ou une seconde liste, comme un rang rendu par un autre fichier que sa liste. Le test de rendu de la
 * liste ne le trouve que s'il fait sortir ce rang (`\main\ListPressFixture::assertIdleRows()`). Elle ne voit pas non plus
 * une case enveloppée rendue par une autre méthode que sa cellule, ni `util-list-press-title` et `util-list-press-all`,
 * que tiennent les tests des justificatifs et des factures (`assertGroupHeads()`).
 *
 * Lancement : dev/test package=design file=ListPressIdleSentinel
 */
class ListPressIdleSentinelTest extends \dev\SentinelTest {

	const RULE_IDLE = 'listPressWithoutIdle';

	const RULE_HAND = 'idleHandWritten';

	const RULE_WRAPPED = 'wrappedCheckbox';

	const EXCLUDED = [
		'main/main/ui/Design.u.php',
	];

	const WITHOUT_IDLE = [
		'accounting/account/ui/Account.u.php:getListPress' => 'chaque compte a sa case dès que la liste a l\'appui long, les deux sous la même condition',
		'accounting/preaccounting/ui/Preaccounting.u.php:getListPress' => 'chaque produit a sa case, posée sans condition, et le corps du tableau n\'a pas d\'autre rang',
		'base/product/ui/Product.u.php:getListPress' => 'chaque produit et chaque famille a sa case ; une variante n\'en a pas, et son rang tr-sub reste hors de la règle, comme l\'en-tête et les intertitres',
		'commercialisation/catalog/ui/Offer.u.php:getListPress' => 'chaque offre a sa case, la tête d\'une famille est un tr-title, hors de la règle, et ses variantes sont dans un tbody sans appui long',
		'production/toolbox/ui/Treatment.u.php:getListPress' => 'chaque traitement a sa case dès que la liste a l\'appui long, les deux sous la même condition',
	];

	const HAND_WRITTEN = [
		'main/design/ui/Design.u.php:util-list-press-idle' => 'l\'index par besoin et la légende de la démonstration nomment la classe',
	];

	const WRAPPED = [
		'commercialisation/amap/ui/Customer.u.php:getCheckbox' => 'la case est dans la liste des adhérents, amap-customers, compacte ; les permanences et les absences, en grille, n\'en ont pas',
		'main/design/ui/Design.u.php:getCheckbox' => 'les démonstrations de listes à cases sont compactes ; celles en grille n\'ont pas de case',
	];

	public function init() {

		foreach($this->getPhpTokens(['getListPress(', 'util-list-press-idle', 'getCheckbox('], '.u.php') as $file => $tokens) {

			if(in_array($file, self::EXCLUDED)) {
				continue;
			}

			$found = self::find($tokens);

			if($found['press'] !== NULL and $found['idle'] === FALSE) {
				$this->addFoundKey(self::RULE_IDLE, $file, 'getListPress', $found['press']);
			}

			if($found['hand'] !== NULL) {
				$this->addFoundKey(self::RULE_HAND, $file, 'util-list-press-idle', $found['hand']);
			}

			if($found['wrapped'] !== NULL and $found['grid']) {
				$this->addFoundKey(self::RULE_WRAPPED, $file, 'getCheckbox', $found['wrapped']);
			}

		}

	}

	public function testEveryListSaysItsIdleRows(): void {
		$this->assertDeclared(self::RULE_IDLE, self::WITHOUT_IDLE, 'liste à appui long dont les rangs sans case ne se disent pas : construire la case avant le rang et passer son HTML à \main\DesignUi::getListPressIdle(), ou déclarer dans WITHOUT_IDLE pourquoi chaque rang a sa case');
	}

	public function testTheClassComesFromTheMethod(): void {
		$this->assertDeclared(self::RULE_HAND, self::HAND_WRITTEN, 'util-list-press-idle écrite à la main : passer par \main\DesignUi::getListPressIdle(), ou déclarer dans HAND_WRITTEN pourquoi le texte la nomme');
	}

	public function testAWrappedCheckboxStaysInACompactList(): void {
		$this->assertDeclared(self::RULE_WRAPPED, self::WRAPPED, 'case enveloppée dans un fichier qui a une util-table-stack sans util-table-stack-compact : poser la case sans enveloppe, ou déclarer dans WRAPPED la liste compacte qui la porte');
	}

	public function testDetector(): void {

		$cases = [
			'une liste sans appel' => ['<?php $h = \'<div \'.\main\DesignUi::getListPress().\'>\';', ['press' => 1]],
			'une liste qui appelle' => ['<?php $h = \main\DesignUi::getListPress().\main\DesignUi::getListPressIdle($check);', ['press' => 1, 'idle' => TRUE]],
			'une liste à son propre mode' => ['<?php $h = \main\DesignUi::getListPress(mode: TRUE);', []],
			'la classe à la main' => ['<?php $h = \'<tr class="tr-even util-list-press-idle">\';', ['hand' => 1]],
			'une classe voisine' => ['<?php $h = \'<tr class="util-list-press-idle-end util-list-press">\';', []],
			'une case enveloppée' => ['<?php $h = \'<div>\'.\main\DesignUi::getCheckbox(\'label\', $check).\'</div>\';', ['wrapped' => 1]],
			'une case enveloppée, son ouverture sur une autre ligne' => ["<?php \$h .= '<div class=\"list-check\">';\n\$h .= \main\DesignUi::getCheckbox('label', \$check);", ['wrapped' => 2]],
			'une case choisie dans son enveloppe' => ['<?php $h = \'<div>\'.($checkable ? \main\DesignUi::getCheckbox(\'label\', $check) : \'\').\'</div>\';', ['wrapped' => 1]],
			'une case construite avant son enveloppe' => ['<?php $check = $write ? \main\DesignUi::getCheckbox(\'label\', $input) : \'\'; $h .= \'<div class="list-check">\'.$check.\'</div>\';', ['wrapped' => 1]],
			'une case sous condition dans sa cellule' => ['<?php $h .= \'<div>\'; if($batches[$e[\'id\']] !== []) { $h .= \main\DesignUi::getCheckbox(\'label\', $input); }', ['wrapped' => 1]],
			'une autre variable dans une cellule' => ['<?php $check = \main\DesignUi::getCheckbox(\'label\', $input); $h .= \'<div>\'.$name.\'</div>\';', []],
			'une case en tête de rang' => ['<?php $h = \'<div class="util-deck-row">\'.\main\DesignUi::getCheckbox(\'label\', $check);', []],
			'une case en tête d\'en-tête' => ['<?php $h = \'<div class="util-table-head">\'.\main\DesignUi::getCheckbox(\'div\', $check);', []],
			'une case après une cellule' => ['<?php $h = \'<div></div>\'.\main\DesignUi::getCheckbox(\'label\', $check);', []],
			'une liste en grille' => ['<?php $h = \'<div class="util-table util-table-stack util-list-cards">\';', ['grid' => TRUE]],
			'une liste compacte' => ['<?php $h = \'<div class="util-table util-table-stack util-table-stack-compact util-list-cards">\';', []],
			'un tableau, dont les cases sont des td' => ['<?php $h = \'<table class="util-table-stack util-list-cards">\';', []],
		];

		foreach($cases as $name => [$code, $expected]) {
			$this->assertEquals(array_merge(['press' => NULL, 'idle' => FALSE, 'hand' => NULL, 'wrapped' => NULL, 'grid' => FALSE], $expected), self::find(\dev\SentinelLib::getTokens($code)), $name);
		}

	}

	/**
	 * Ce qu'un fichier écrit : la ligne de son premier `getListPress()` sans mode, s'il appelle `getListPressIdle()`, la
	 * ligne de la classe écrite à la main, celle de sa première case enveloppée, et s'il ouvre une liste en grille.
	 *
	 * @return array{press: ?int, idle: bool, hand: ?int, wrapped: ?int, grid: bool}
	 */
	private static function find(array $tokens): array {

		$found = ['press' => NULL, 'idle' => FALSE, 'hand' => NULL, 'wrapped' => NULL, 'grid' => FALSE];
		$previous = '';
		$assigned = NULL;
		$checkboxes = [];

		foreach($tokens as $position => [$type, $text, $line]) {

			if($type === T_STRING and ($tokens[$position + 1][1] ?? NULL) === '(') {

				if($text === 'getListPress' and $tokens[$position + 2][1] === ')') {
					$found['press'] ??= $line;
				} else if($text === 'getListPressIdle') {
					$found['idle'] = TRUE;
				} else if($text === 'getCheckbox') {

					$checkboxes[$assigned ?? ''] = TRUE;

					if(self::isWrapper($previous)) {
						$found['wrapped'] ??= $line;
					}

				}

			}

			// La case construite avant sa cellule : la variable qu'une instruction affecte, puis sa lecture dans le div
			if($type === ';') {
				$assigned = NULL;
			} else if($type === T_VARIABLE) {

				if(($tokens[$position + 1][0] ?? NULL) === '=') {
					$assigned = $text;
				} else if(isset($checkboxes[$text]) and $tokens[$position - 1][0] === '.' and self::isWrapper($previous)) {
					$found['wrapped'] ??= $line;
				}

			}

			if($type !== T_CONSTANT_ENCAPSED_STRING and $type !== T_ENCAPSED_AND_WHITESPACE) {
				continue;
			}

			$string = ($type === T_CONSTANT_ENCAPSED_STRING) ? substr($text, 1, -1) : $text;

			// Une clé ou un droit écrits entre la cellule et sa case ne ferment pas la cellule
			if(str_contains($string, '<')) {
				$previous = $string;
			}

			if(preg_match('/(?<![\w-])util-list-press-idle(?![\w-])/', $string) === 1) {
				$found['hand'] ??= $line;
			}

			if(
				preg_match('/(?<![\w-])util-table(?=[\s"\']).*(?<![\w-])util-table-stack(?![\w-])/', $string) === 1 and
				str_contains($string, 'util-table-stack-compact') === FALSE
			) {
				$found['grid'] = TRUE;
			}

		}

		return $found;

	}

	/** La chaîne ouvre une cellule en div, et ni un rang ni une tête, dont la case serait l'enfant direct. */
	private static function isWrapper(string $text): bool {

		return (
			preg_match('/<div(?<attributes>[^<>]*)>$/', $text, $match) === 1 and
			preg_match('/-(?:row|head)(?![\w-])/', $match['attributes']) === 0
		);

	}

}
?>
