<?php
namespace pass;

/**
 * Ce que les tests d'abonnement lisent dans la fiche rendue, et la lecture d'un rendu que les autres écrans partagent. Le
 * décor et le rendu des pages sont dans `PassFixtureTest`, dont les tests héritent.
 */
abstract class RecordFixtureTest extends \catalog\CatalogFixtureTest {

	abstract protected function renderView(string $page, string $name, array $input): array;

	/**
	 * La fiche d'un abonnement telle que la vue la rend : sa tête, la première rangée dont la valeur ressort, par son
	 * libellé, cette valeur et ce qui la suit sur sa ligne, la précision dessous et si elle porte la teinte des rangées à
	 * faire, vide quand aucune ne ressort ; puis son corps, et le titre de la page.
	 *
	 * @return array{0: array{0: string, 1: string, 2: string, 3: bool}, 1: string, 2: string}
	 */
	protected function renderRecordHead(Pass $ePass): array {

		[, $body, $template] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);

		$this->assertDecorPresent(str_contains($body, '<ul class="util-record-list">'), 'les rangées de la fiche');

		preg_match('/<li class="util-record-item( util-record-item-todo)?[^"]*"><div class="util-record-label">([^<]*)<\/div><div class="util-record-value"><span class="util-record-lead[^"]*">(.*?)<\/span>([^<]*)(?:<div class="util-annotation">([^<]*)<\/div>)?/', $body, $matches);

		return [[$matches[2] ?? '', rtrim(($matches[3] ?? '').($matches[4] ?? '')), $matches[5] ?? '', ($matches[1] ?? '') !== ''], $body, $template->mainTitle];

	}

	/**
	 * Le HTML de chaque rangée de la fiche (`PassUi::getRecord()`), par son libellé.
	 *
	 * @return array<string, string>
	 */
	protected function getRecordItems(string $body): array {

		preg_match_all('/<li class="util-record-item[^"]*"><div class="util-record-label">([^<]*)<\/div>.*?<\/li>/s', $body, $matches);

		return array_combine($matches[1], $matches[0]);

	}

	// Ce que dit une rangée de la fiche, sans son libellé, vide quand la fiche ne l'a pas
	protected function readRecordItem(string $body, string $label): string {
		return self::readRendered(preg_replace('/<div class="util-record-label">[^<]*<\/div>/', '', $this->getRecordItems($body)[$label] ?? ''));
	}

	// Un bloc de la colonne de droite de la fiche, par son titre, vide quand la fiche ne l'a pas
	protected function getRecordBlock(string $body, string $title): string {

		$blocks = preg_split('/(?=<div class="util-block bg-secondary-tint")/', $body);

		return array_find(array_slice($blocks, 1), fn(string $block) => str_contains($block, '<h3>'.$title.'</h3>')) ?? '';

	}

	/**
	 * Le HTML de chaque livraison de la fiche (`deliveries`), ou de chaque ligne de son bloc « Règlements » (`payments`), les
	 * règlements reçus puis ce qui reste à payer.
	 *
	 * @return list<string>
	 */
	protected function getRecordRows(string $body, string $list): array {

		[$html, $row] = match($list) {
			'deliveries' => [preg_split('/<div class="util-(?:record-actions|block) /', strstr($body, 'pass-record-deliveries') ?: '')[0], '<div class="util-table-row'],
			'payments' => [strstr($this->getRecordBlock($body, s("Règlements")), '</ol>', TRUE) ?: '', '<li class="util-procedure-step'],
		};

		return array_map(fn(string $content) => $row.$content, array_slice(explode($row, $html), 1));

	}

	/**
	 * Ce que disent les mêmes lignes.
	 *
	 * @return list<string>
	 */
	protected function readRecordRows(string $body, string $list): array {
		return array_map(self::readRendered(...), $this->getRecordRows($body, $list));
	}

	/**
	 * Les gestes en disques de la fiche, dans leur ordre : le texte de chacun, sa cause comprise quand il est éteint, et
	 * s'il est ouvert.
	 *
	 * @return array<string, bool>
	 */
	protected function getDiscs(string $body): array {

		preg_match_all('/<a [^>]*class="util-disc-link( disabled)?"[^>]*>(.*?)<\/a>/s', $body, $matches, PREG_SET_ORDER);

		$discs = [];

		foreach($matches as [, $disabled, $label]) {
			$discs[trim(strip_tags(str_replace('<span class="util-annotation">', ' ', $label)))] = ($disabled === '');
		}

		return $discs;

	}

	// Le texte d'un rendu, ses balises remplacées par une espace
	protected static function getText(string $html): string {
		return trim(preg_replace('/[ \t\n]+/', ' ', strip_tags(str_replace('<', ' <', $html))));
	}

	// Le même, ses entités décodées et ses espaces insécables ramenées à des espaces, pour un attendu écrit en clair
	protected static function readRendered(string $html): string {
		return str_replace(["\u{A0}", "\u{202F}"], ' ', html_entity_decode(self::getText($html)));
	}

	protected static function parseRendered(string $html): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);
	}

	// Le texte d'un élément de la page rendue
	protected static function readElement(\Dom\Element $element): string {
		return html_entity_decode(self::getText($element->innerHTML));
	}

}
?>
