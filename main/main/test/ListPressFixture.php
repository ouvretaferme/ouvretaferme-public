<?php
namespace main;

/**
 * Les rangs sans case d'une liste à appui long (`\main\DesignUi::getListPress()`), pour les tests de chaque liste qui en a.
 *
 * La feuille du socle atténue `util-list-press-idle` tant qu'une case est cochée : la classe suit la case, sur chaque rang
 * et sur lui seul, ou la case de son groupe quand il en a un (`getListPressGroup()`). L'en-tête, les intertitres et les rangs `tr-sub`, que la règle écarte, ne sont pas des rangs ici.
 *
 * L'intertitre qui coche son groupe garde, dans la carte, la place de sa case : ses autres cellules portent
 * `util-list-press-title`, l'étiquette de sa case `util-list-press-all`.
 *
 * Un trait, hors d'un `.t.php` que le lanceur instancierait : chaque test qui en fait `use` le charge d'abord par
 * `require_once`.
 */
trait ListPressFixture {

	/** `$idle` rangs de la liste n'ont pas de case active, ni eux ni leur groupe, `$active` en ont une, et la classe est sur les premiers seulement. */
	protected function assertIdleRows(int $idle, int $active, string $html, string $message): void {

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);

		$found = [
			'sans case' => 0,
			'avec case' => 0,
			'sans case et sans la classe' => [],
			'avec case et avec la classe' => [],
		];

		foreach($document->querySelectorAll('[data-list-press]:not([data-list-press="mode"]) > :not(.util-table-head, .util-table-title, .tr-title, .tr-sub)') as $row) {

			$hasCheck = array_any(
				iterator_to_array($row->parentElement->children),
				fn(\Dom\Element $item) => (
					($item === $row or ($row->hasAttribute('data-list-press-group') and $item->getAttribute('data-list-press-group') === $row->getAttribute('data-list-press-group'))) and
					$item->querySelector('[name="batch[]"]:not([disabled])') !== NULL
				)
			);
			$hasClass = $row->classList->contains('util-list-press-idle');

			$found[$hasCheck ? 'avec case' : 'sans case']++;

			if($hasCheck === $hasClass) {
				$found[$hasCheck ? 'avec case et avec la classe' : 'sans case et sans la classe'][] = trim(preg_replace('/\s+/u', ' ', $row->textContent));
			}

		}

		$this->assertEquals(['sans case' => $idle, 'avec case' => $active, 'sans case et sans la classe' => [], 'avec case et avec la classe' => []], $found, $message);

	}

	/** `$heads` intertitres de la liste cochent leur groupe, et chacun a ses classes. */
	protected function assertGroupHeads(int $heads, string $html, string $message): void {

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);
		$count = fn(string $selector) => $document->querySelectorAll('tr.tr-title:has(> td.td-checkbox .batch-all)'.$selector)->length;

		$this->assertEquals(['intertitres' => $heads, 'cellules sans la classe' => 0, 'étiquettes sans la classe' => 0], [
			'intertitres' => $count(''),
			'cellules sans la classe' => $count(' > td:not(.td-checkbox, .util-list-press-title)'),
			'étiquettes sans la classe' => $count(' > td.td-checkbox > label:not(.util-list-press-all)'),
		], $message);

	}

}
