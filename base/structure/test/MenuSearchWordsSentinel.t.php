<?php
namespace structure;

/**
 * Chaque entrée du menu a-t-elle ses mots de recherche, et chaque ligne de mots désigne-t-elle encore une entrée ?
 *
 * **De quoi c'est l'inventaire.** Les entrées que le menu d'une structure peut rendre, lues dans les sources de
 * `MenuUi` : un onglet qui mène lui-même quelque part (les bras de l'attribution de `$hasLink` dans
 * `getTabEntries()`), et chaque sous-entrée qu'un onglet nomme (les bras de `getCategoryName()` et de
 * `getCategoryShortName()`), sauf les outils de l'onglet Ferme, qui sont ceux de `toolbox\ToolboxSetting::TOOLS`. Ce n'est pas l'inventaire de ce qu'une
 * structure ouvre : une entrée d'AMAP, que la recherche n'ouvre pas, a sa ligne aussi, vide.
 *
 * **Pourquoi une sentinelle.** `MenuUi::getTabEntries()` lit les mots sans défaut : une entrée neuve sans ligne fait
 * échouer « Chercher une page » chez qui l'ouvre, et une ligne dont l'entrée a disparu ou changé de nom ne trouve plus
 * rien sans que rien ne lève. Le code fait foi : une entrée apparue reçoit sa ligne dans `MenuSearchUi::getWords()`
 * (ou `toolbox\ToolUi::getSearchTerms()`), une ligne qui ne désigne plus rien se retire.
 *
 * Lecture des sources seules, rien n'est écrit en base.
 *
 * Lancement : dev/test package=structure file=MenuSearchWordsSentinel
 */
class MenuSearchWordsSentinelTest extends \Test {

	public function testEveryMenuEntryHasItsWords(): void {

		$entries = array_merge($this->getLinkTabs(), $this->getCategories());

		$this->assertTrue(count($entries) > 20, 'les entrées du menu sont introuvables dans les sources de MenuUi : la sentinelle ne peut rien comparer');

		$words = array_keys(MenuSearchUi::getWords());

		$missing = array_values(array_diff($entries, $words));
		$this->assertEquals([], $missing, 'entrées du menu sans ligne dans MenuSearchUi::getWords(), à y ajouter, avec ses mots ou vide et sa raison : '.implode(', ', $missing));

		$stale = array_values(array_diff($words, $entries));
		$this->assertEquals([], $stale, 'lignes de MenuSearchUi::getWords() qui ne désignent plus aucune entrée du menu, à retirer : '.implode(', ', $stale));

	}

	public function testEveryToolHasItsWords(): void {

		$tools = array_keys(\toolbox\ToolUi::getSearchTerms());

		$missing = array_values(array_diff(\toolbox\ToolboxSetting::TOOLS, $tools));
		$this->assertEquals([], $missing, 'outils sans ligne dans ToolUi::getSearchTerms(), à y ajouter : '.implode(', ', $missing));

		$stale = array_values(array_diff($tools, \toolbox\ToolboxSetting::TOOLS));
		$this->assertEquals([], $stale, 'lignes de ToolUi::getSearchTerms() qui ne désignent plus aucun outil, à retirer : '.implode(', ', $stale));

		$named = array_map(fn(string $category) => substr($category, strlen('farm/')), $this->getCategories('farm'));
		$this->assertEquals([], array_values(array_intersect($named, \toolbox\ToolboxSetting::TOOLS)), 'getCategoryName() nomme des outils : leurs mots vivent dans ToolUi::getSearchTerms(), pas ici');

	}

	/**
	 * Un mot est une chaîne non vide, une phrase une chaîne : une ligne de travers ferait échouer la recherche à la
	 * lecture, et non ici.
	 */
	public function testEveryLineHasTheSameShape(): void {

		foreach(MenuSearchUi::getWords() as $entry => $words) {

			$this->assertEquals(['terms', 'text'], array_keys($words), $entry.' : la ligne porte terms puis text, et rien d\'autre');

			foreach($words['terms'] as $term) {
				$this->assertTrue(is_string($term) and $term !== '', $entry.' : un mot vide');
			}

			$this->assertTrue(is_string($words['text']), $entry.' : la phrase est une chaîne');

		}

		foreach(\toolbox\ToolUi::getSearchTerms() as $tool => $terms) {
			foreach($terms as $term) {
				$this->assertTrue(is_string($term) and $term !== '', $tool.' : un mot vide');
			}
		}

	}

	/**
	 * Les onglets qui portent un lien : les clés du `match` qui attribue `$hasLink` dans `getTabEntries()`.
	 */
	private function getLinkTabs(): array {

		$tokens = $this->getMethodTokens('getTabEntries');

		$start = NULL;

		foreach($tokens as $position => $token) {
			if(is_array($token) and $token[0] === T_VARIABLE and $token[1] === '$hasLink') {
				$start = $position;
				break;
			}
		}

		$this->assertTrue($start !== NULL, 'l\'attribution de $hasLink est introuvable dans getTabEntries()');

		return ($start === NULL) ? [] : array_merge(...array_values($this->getMatchKeys(array_slice($tokens, $start), 1)));

	}

	/**
	 * Les sous-entrées que `getCategoryName()` ou `getCategoryShortName()` nomment, en `<menu>/<catégorie>`, ou celles
	 * d'un seul onglet. Les deux se lisent : le registre phytosanitaire tient son nom des outils (`default` de
	 * `getCategoryName()`), et seul son nom court le désigne.
	 */
	private function getCategories(?string $only = NULL): array {

		$categories = [];

		foreach(['getCategoryName', 'getCategoryShortName'] as $method) {

			foreach($this->getMatchKeys($this->getMethodTokens($method), 2) as $section => $names) {

				if($only !== NULL and $section !== $only) {
					continue;
				}

				foreach($names as $name) {
					$categories[] = $section.'/'.$name;
				}

			}

		}

		return array_values(array_unique($categories));

	}

	/**
	 * Les clés des `match` du code lu : au premier niveau la liste des clés du premier `match`, au second, pour chaque
	 * clé du premier, les clés du `match` qu'elle ouvre. Une clé est une chaîne suivie de `=>` ou de `,` au niveau de
	 * son `match`, hors parenthèses et crochets.
	 *
	 * @return array [clé du premier niveau => [clé du second, …]] au niveau 2, [0 => [clé, …]] au niveau 1
	 */
	private function getMatchKeys(array $tokens, int $levels): array {

		$keys = [];
		$depth = 0;
		$nesting = 0;
		$section = NULL;
		$base = NULL;

		// La lecture part du premier `match`, pour que les parenthèses et les crochets ouverts avant lui ne comptent pas
		foreach($tokens as $position => $token) {
			if(is_array($token) and $token[0] === T_MATCH) {
				$tokens = array_slice($tokens, $position);
				break;
			}
		}

		foreach($tokens as $position => $token) {

			$text = is_array($token) ? $token[1] : $token;

			if($text === '(' or $text === '[') {
				$nesting++;
			} else if($text === ')' or $text === ']') {
				$nesting--;
			} else if($text === '{') {
				$depth++;
				$base ??= $depth;
			} else if($text === '}') {
				$depth--;
				if($base !== NULL and $depth < $base) {
					break;
				}
			}

			if($base === NULL or $nesting > 0 or is_array($token) === FALSE or $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
				continue;
			}

			$next = $this->getNext($tokens, $position);

			if($next !== '=>' and $next !== ',') {
				continue;
			}

			$key = substr($token[1], 1, -1);

			if($depth === $base) {
				if($levels === 1) {
					$keys[0][] = $key;
				} else {
					$section = $key;
					$keys[$section] = [];
				}
			} else if($levels === 2 and $depth === $base + 1) {
				$keys[$section][] = $key;
			}

		}

		return $keys;

	}

	private function getNext(array $tokens, int $position): ?string {

		for($next = $position + 1; $next < count($tokens); $next++) {
			if(is_array($tokens[$next]) and $tokens[$next][0] === T_WHITESPACE) {
				continue;
			}
			return is_array($tokens[$next]) ? $tokens[$next][1] : $tokens[$next];
		}

		return NULL;

	}

	/** Les jetons du corps d'une méthode de `MenuUi`. */
	private function getMethodTokens(string $method): array {

		$reflection = new \ReflectionMethod(MenuUi::class, $method);
		$lines = file($reflection->getFileName());

		return token_get_all('<?php '.implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1)));

	}

}
?>
