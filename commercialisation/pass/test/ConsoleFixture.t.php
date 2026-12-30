<?php
namespace pass;

/**
 * Ce que les tests d'abonnement lisent dans la page des abonnements rendue.
 */
abstract class ConsoleFixtureTest extends RecordFixtureTest {

	/**
	 * Les listes de l'onglet « Abonnés » : le total, puis le texte de chaque cellule de chaque ligne. Celle des abonnements n'a
	 * ni titre ni total, et est rendue sous un titre vide, son total à NULL ; les échéances à venir de « Reste dû » le sont sous
	 * le titre de leur pli, suivi de son compte (`OfferUi::getNextPayments()`).
	 *
	 * @return array<string, array{0: ?string, 1: list<list<string>>}>
	 */
	protected function getConsoleSections(string $html): array {

		$sections = [];

		foreach(self::parseRendered($html)->querySelectorAll('.pass-found, .pass-renew, .pass-debits, .pass-dues') as $list) {

			$title = $list->closest('.util-fold')?->querySelector('.util-title');

			$sections[($title === NULL) ? '' : self::readElement($title->querySelector('h3'))] = [($title === NULL) ? NULL : self::readElement($title->querySelector('b')), self::readRows($list)];

		}

		return $sections;

	}

	/**
	 * Le texte de chaque cellule de chaque ligne d'une liste, par la classe de ses colonnes (`OfferUi::getList()`), vide quand la
	 * page ne l'a pas.
	 *
	 * @return list<list<string>>
	 */
	protected function getListRows(string $html, string $class): array {

		$list = self::parseRendered($html)->querySelector('.util-table.'.$class);

		return ($list === NULL) ? [] : self::readRows($list);

	}

	/**
	 * Les lignes d'une liste, par la classe de ses colonnes, telles que la carte du téléphone les montre : ses cellules, sous
	 * l'intitulé et l'unité que la carte y imprime, puis ce qu'elle met au bout du nom, puis les gestes que son glissé
	 * découvre. Ce que la carte cache et ce qui est vide n'y sont pas.
	 *
	 * @return list<array{0: list<string>, 1: list<string>, 2: list<string>}>
	 */
	protected function getPhoneRows(string $html, string $class): array {

		$rows = [];

		foreach(self::parseRendered($html)->querySelectorAll('.'.$class.' > .util-table-row') as $row) {

			$swipe = array_map(fn(\Dom\Element $gesture) => self::readRendered($gesture->innerHTML), iterator_to_array($row->querySelectorAll('.util-list-swipe > a'), FALSE));

			foreach(iterator_to_array($row->querySelectorAll('.hide-sm-down, .util-table-stack-table-only, .util-list-swipe'), FALSE) as $hidden) {
				$hidden->remove();
			}

			$cells = [];
			$end = [];

			foreach($row->children as $cell) {

				$text = self::readRendered($cell->innerHTML);

				if($text === '') {
					continue;
				}

				$text = trim($text.' '.$cell->getAttribute('data-unit'));

				if($cell->classList->contains('util-table-stack-action')) {
					$end[] = $text;
				} else {
					$cells[] = trim($cell->getAttribute('data-label').' '.$text);
				}

			}

			$rows[] = [$cells, $end, $swipe];

		}

		return $rows;

	}

	// Les fiches que les lignes de la liste ouvrent, sans leur retour, dans l'ordre de la page
	protected function getRowUrls(string $html): array {

		return array_map(
			fn(\Dom\Element $link) => strstr($link->getAttribute('href'), '?', TRUE),
			iterator_to_array(self::parseRendered($html)->querySelectorAll(':is(.pass-found, .pass-renew) > .util-table-row > .util-table-stack-action > a'), FALSE)
		);

	}

	private static function readRows(\Dom\Element $list): array {

		$rows = [];

		foreach($list->querySelectorAll('.util-table-row') as $row) {
			$rows[] = array_map(self::readElement(...), iterator_to_array($row->children, FALSE));
		}

		return $rows;

	}

	/**
	 * Les blocs de l'onglet « Livraisons » (`OfferUi::getDates()`), par leur titre suivi de son compte : s'il est un pli fermé,
	 * puis le texte de chaque cellule de chaque date.
	 *
	 * @return array<string, array{0: bool, 1: list<list<string>>}>
	 */
	protected function getConsoleDates(string $html): array {

		$blocks = [];

		foreach(self::parseRendered($html)->querySelectorAll('.util-stack > *') as $block) {
			// Les pastilles d'une date se lisent à part (`readDateStates()`)
			foreach(iterator_to_array($block->querySelectorAll('.btn-badge, .dropdown-list'), FALSE) as $status) {
				$status->remove();
			}

			$blocks[self::readElement($block->querySelector('h3'))] = [$block->classList->contains('util-fold') and $block->classList->contains('util-fold-open') === FALSE, self::readRows($block)];
		}

		return $blocks;

	}

	/**
	 * Les pastilles de chaque date de l'onglet « Livraisons » : ce que chacune dit, puis les états que son menu propose, `NULL`
	 * sans menu.
	 *
	 * @return array<string, list<array{0: string, 1: ?list<string>}>>
	 */
	protected function readDateStates(string $html): array {

		$dates = [];

		foreach(self::parseRendered($html)->querySelectorAll('.pass-dates > .util-table-row') as $row) {

			$states = [];

			foreach($row->querySelectorAll('.btn-badge') as $button) {

				$list = $button->nextElementSibling;
				$isMenu = $button->classList->contains('dropdown-toggle');

				$states[] = [
					trim(self::readRendered($button->innerHTML)),
					$isMenu ? array_map(fn(\Dom\Element $entry) => trim(self::readRendered($entry->innerHTML)), iterator_to_array($list->querySelectorAll('a'), FALSE)) : NULL
				];

			}

			$dates[self::readElement($row->querySelector('b'))] = $states;

		}

		return $dates;

	}

	// La page d'une offre, comme `renderView()`
	protected function renderOfferPage(Offer $eOffer): array {
		return $this->renderView('pass/index', '/ferme/{id}/abonnements/offre/{offer}', ['id' => (string)$eOffer['structure']['id'], 'offer' => (string)$eOffer['id']]);
	}

	// Le jour d'une ligne tel qu'il se lit, ses espaces insécables décodées
	protected function getShortDate(string $date): string {
		return html_entity_decode(PassUi::getShortDate($date));
	}

	// Le même, sans le nom du jour
	protected function getDayMonth(string $date): string {
		return html_entity_decode(\util\DateUi::dayMonthShort($date));
	}

	/**
	 * Les onglets de la page des abonnements, par leur nom : l'adresse, si l'onglet est ouvert, et ce qui suit son nom.
	 *
	 * @return array<string, array{0: string, 1: bool, 2: string}>
	 */
	protected function getConsoleTabs(string $html): array {

		$tabs = [];

		foreach(self::parseRendered($html)->querySelectorAll('.tabs-page .tab-item') as $tab) {

			$name = self::readElement($tab->querySelector('.tab-item-name'));
			$tabs[$name] = [$tab->getAttribute('href'), $tab->classList->contains('selected'), trim(substr(self::readElement($tab), strlen($name)))];

		}

		return $tabs;

	}

	/**
	 * Les tuiles de l'onglet « Abonnés », par leur intitulé : le chiffre en grand, ce qui est écrit dessous, la teinte
	 * (`warning` en alerte, `muted` éteinte, vide sinon), et si la tuile est marquée.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
	 */
	protected function getConsoleViews(string $html): array {

		$views = [];

		foreach(self::parseRendered($html)->querySelectorAll('a.util-figure') as $figure) {

			$under = $figure->querySelector('.util-figure-label:not(.util-figure-label-top)');

			$tone = '';

			if($figure->classList->contains('util-deck-accent-warning')) {
				$tone = 'warning';
			} else if($figure->classList->contains('util-figure-muted')) {
				$tone = 'muted';
			}

			$views[self::readElement($figure->querySelector('.util-figure-label-top'))] = [
				self::readElement($figure->querySelector('.util-figure-value')),
				($under === NULL) ? '' : self::readElement($under),
				$tone,
				$figure->classList->contains('util-figure-selected'),
			];

		}

		return $views;

	}

}
?>
