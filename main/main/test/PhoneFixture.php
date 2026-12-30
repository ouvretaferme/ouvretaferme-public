<?php
namespace main;

/**
 * Le HTML d'une liste tel qu'un téléphone le montre, ou tel que le bureau le montre, pour les tests qui jugent ce qu'elle
 * y garde.
 *
 * Ce que l'écran cache est retiré du document, et non écarté à la lecture d'un texte : un cas ne peut trouver ni une
 * colonne cachée, ni un lien qu'elle portait. Le rendu lui-même se juge dans Chrome.
 *
 * Un trait, hors d'un `.t.php` que le lanceur instancierait : chaque test qui en fait `use` le charge d'abord par
 * `require_once`.
 */
trait PhoneFixture {

	/**
	 * Ce que le socle ne montre pas à 360 px : une cellule du bureau, une classe d'une largeur, et la tête d'une liste en
	 * cartes, sauf sous les variantes qui la gardent (`component.css`, « util-table-stack-headed » et « util-table-compare »).
	 */
	private const array PHONE_HIDDEN = [
		'.util-table-stack-table-only',
		'.hide', '.hide-xl-down', '.hide-lateral-down', '.hide-lg-down', '.hide-md-down', '.hide-sm-down', '.hide-xs-down', '.hide-xxs-down',
		'.util-table-stack:not(.util-table-stack-headed, .util-table-stack-sort) > .util-table-head',
		'.util-table-stack:not(.util-table-stack-headed, .util-table-stack-equal-head, .util-table-compare) > thead',
		':is(.util-table-stack-equal-head, .util-table-compare) > thead > tr:not(.util-table-stack-head)',
	];

	/** La page servie en entier. Une absence se juge ici : un élément que le téléphone cache serait encore servi. */
	protected function getServedDocument(string $html): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);
	}

	protected function getPhoneDocument(string $html): \Dom\HTMLDocument {

		$document = $this->getServedDocument($html);

		foreach($document->querySelectorAll(implode(', ', self::PHONE_HIDDEN)) as $node) {
			$node->remove();
		}

		return $document;

	}

	/** La page telle que le bureau la montre : ce que les feuilles du socle y cachent dès 768 px est retiré du document. */
	protected function getDesktopDocument(string $html): \Dom\HTMLDocument {

		$document = $this->getServedDocument($html);

		foreach(['component', 'reboot'] as $sheet) {

			foreach(\dev\CssLib::parse(file_get_contents(LIME_DIRECTORY.'/main/main/static/css/'.$sheet.'.css')) as $rule) {

				if($rule['property'] !== 'display' or $rule['value'] !== 'none' or $rule['media'] !== '@media (min-width: 768px)') {
					continue;
				}

				foreach($document->querySelectorAll($rule['selector']) as $node) {
					$node->remove();
				}

			}

		}

		return $document;

	}

	/** Le texte d'un élément du document, ses blancs réduits ; vide pour un élément que le téléphone ne montre pas. */
	protected function getPhoneText(?\Dom\Element $element): string {
		return ($element === NULL) ? '' : trim(preg_replace('/\s+/u', ' ', $element->textContent));
	}

	/** Les intitulés que la tête d'une liste garde, en grille ou en tableau, dans leur ordre. */
	protected function getPhoneHead(\Dom\HTMLDocument $document): array {
		return array_values(array_filter(array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('.util-table-head > div, thead > tr > th'))), fn(string $text) => $text !== ''));
	}

	/**
	 * La tête de chaque liste comparée (`\main\DesignUi::getCompareHead()`) : l'intitulé de gauche et la ligne qu'il porte dessous,
	 * puis ceux de droite. Une ligne que la tête n'a pas est vide.
	 */
	protected function getPhoneCompareHeads(\Dom\HTMLDocument $document): array {

		$heads = [];

		foreach($document->querySelectorAll('.util-table-compare > thead > .util-table-stack-head') as $row) {

			$head = [];

			foreach($row->children as $cell) {

				$detail = $this->getPhoneText($cell->querySelector('.util-annotation'));

				$head[] = mb_substr($this->getPhoneText($cell), 0, -mb_strlen($detail) ?: NULL);
				$head[] = $detail;

			}

			$heads[] = $head;

		}

		return $heads;

	}

	/** Les intitulés de cette tête qui trient, chacun avec la colonne que son lien demande, sans son sens. */
	protected function getPhoneSorts(\Dom\HTMLDocument $document): array {

		$sorts = [];

		foreach($document->querySelectorAll('.util-table-head a') as $link) {
			parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY) ?? '', $query);
			$sorts[$this->getPhoneText($link)] = rtrim($query['sort'] ?? '', '-');
		}

		return $sorts;

	}

}
?>
