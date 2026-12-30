<?php
namespace main;

/**
 * Le plateau qu'un glissé découvre sur un rang au téléphone (`DesignUi::getListSwipe()`), lu dans le HTML d'une liste.
 * C'est un raccourci : chacun de ses gestes porte les attributs d'un autre lien du même rang, le plus souvent une entrée
 * de son menu.
 *
 * Un trait, hors d'un `.t.php` que le lanceur instancierait : chaque test qui en fait `use` le charge d'abord par
 * `require_once`.
 */
trait ListSwipeFixture {

	/**
	 * @param array<string, string> $gestures L'adresse que chaque mot du plateau ouvre ou envoie, dans leur ordre ; vide pour
	 *   un rang qui ne glisse pas.
	 */
	protected function assertSwipe(array $gestures, \Dom\Element $row, string $message): void {

		$actions = iterator_to_array($row->querySelectorAll('.util-list-swipe > .util-list-swipe-action'));
		$others = array_map($this->getGestureAttributes(...), iterator_to_array($row->querySelectorAll('a:not(.util-list-swipe-action)')));

		$this->assertEquals(array_keys($gestures), array_map(fn($action) => $action->textContent, $actions), $message.' : les gestes du plateau');
		$this->assertEquals(array_values($gestures), array_map(fn($action) => $action->getAttribute('href') ?? $action->getAttribute('data-ajax'), $actions), $message.' : ce que chacun ouvre ou envoie');
		$this->assertEquals($gestures !== [], $row->querySelector('.util-list-swipe') !== NULL, $message.' : un rang sans geste n\'a pas de plateau');

		foreach($actions as $action) {

			$attributes = $this->getGestureAttributes($action);

			$this->assertTrue(in_array($attributes, $others), $message.' : « '.$action->textContent.' » porte les mêmes attributs qu\'un autre lien du rang ('.json_encode($attributes).')');

		}

	}

	/** Ce que le geste ouvre, envoie et fait confirmer : ses attributs, hors de la classe qui l'habille. */
	private function getGestureAttributes(\Dom\Element $link): array {

		$attributes = [];

		foreach($link->attributes as $attribute) {
			if($attribute->name !== 'class') {
				$attributes[$attribute->name] = $attribute->value;
			}
		}

		ksort($attributes);

		return $attributes;

	}

}
?>
