<?php
namespace design;

/**
 * L'index par besoin en texte brut, lu par un agent sans navigateur (`design/finder`). Une entrée par
 * section, rangée sous sa famille : le composant et ses fonctions en tête, séparés d'une virgule, puis une
 * rangée par rubrique, en retrait d'une espace et ouverte par son nom en minuscules. Les variantes se
 * suivent après une virgule, et « > » mène d'un besoin au voisin qui le sert. Sans colonne alignée, sans deux-points
 * ni ligne vide entre deux entrées, que le retrait des rubriques sépare déjà : chaque octet compte sous FinderLib::LIMIT.
 *
 * Le fichier du produit qui pose le plus le composant d'une section ne s'y lit pas : `design/finder:screens` le rend
 * à part (getScreens()), qu'un agent ouvre quand il cherche l'écran analogue, et ces rangées ne pèsent pas sous
 * FinderLib::LIMIT.
 */
class FinderUi {

	public function getText(array $families, array $entries): string {

		$h = s("Index par besoin du design system")."\n";

		$h .= s("Lu en entier avant d'écrire un écran. Chaque entrée donne un composant, ses fonctions, dont celles écrites sans leur classe Ui prennent celle de la fonction qui les précède, et la [clé] de sa section, puis le besoin servi, les variantes et ce qu'il laisse au voisin nommé après « > ». /design/?section=<clé>&agents ouvre la fiche entière. Pour trouver l'écran analogue, lancez php framework/lime.php -e dev design/finder:screens, qui rend, pour chaque [clé] dont un écran pose le composant, le fichier du produit qui le pose le plus, en package/Fichier, avec « +N » quand N autres le posent. Pour un besoin que l'index ne sert pas, ajoutez un composant au design system plutôt qu'une classe dans un package.")."\n";

		$family = NULL;

		foreach($entries as $entry) {

			if($entry['family'] !== $family) {
				$family = $entry['family'];
				$h .= "\n".'== '.$families[$family]['title'].' =='."\n";
			}

			// Un point médian sépare les classes d'un composant, dans sa fiche comme dans FinderLib::getEntries() pour une
			// section sans fiche : l'index les rend séparées d'une virgule, comme les fonctions.
			$h .= implode(', ', self::getHeadNames(array_merge(explode(' · ', $entry['component']), $entry['functions']))).' ['.$entry['section'].']'."\n";

			if($entry['needs'] !== []) {
				$h .= ' '.s("pour").' '.implode(' ; ', $entry['needs'])."\n";
			}

			if($entry['names'] !== []) {
				$h .= ' '.s("variantes").' '.implode(', ', $entry['names'])."\n";
			}

			if($entry['not'] !== []) {
				$h .= ' '.s("pas pour").' '.implode(' ; ', array_map(fn(array $neighbour) => $neighbour[0].' > '.$neighbour[1], $entry['not']))."\n";
			}

		}

		return $h;

	}

	/**
	 * Le fichier du produit qui pose le plus le composant de chaque section qu'un écran pose, une rangée par section
	 * dans l'ordre de l'index : la clé entre crochets, puis le fichier en package/Fichier, suivi de « +N » quand N autres
	 * le posent. `$screens` est le rendu de FinderLib::getScreens().
	 */
	public function getScreens(array $screens): string {

		$h = s("Fichiers du produit, par section du design system")."\n";

		foreach($screens as $section => $screen) {
			$h .= '['.$section.'] '.$screen['file'].(($screen['files'] > 1) ? ' +'.($screen['files'] - 1) : '')."\n";
		}

		return $h;

	}

	/**
	 * Une fonction qui suit une fonction de la même classe perd sa classe : « DesignUi::getDeckHead(),
	 * getDeckToggle() ». La classe reste devant la première, d'où l'agent la relit.
	 */
	private static function getHeadNames(array $names): array {

		$heads = [];
		$previous = NULL;

		foreach($names as $name) {

			$class = preg_match('/^[A-Z][A-Za-z]*Ui::/', $name, $match) ? $match[0] : NULL;
			$heads[] = ($class !== NULL and $class === $previous) ? substr($name, strlen($class)) : $name;
			$previous = $class;

		}

		return $heads;

	}

}
?>
