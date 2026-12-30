<?php
namespace util;

class PaginationTest extends \Test {

	/**
	 * Les pages proposées autour de la page courante, flèches de début et de fin comprises, l'adresse de chacune et le
	 * champ « Aller à » que lit `Lime.Pagination.form()`.
	 */
	public function testWithoutAjax() {

		// Page courante, nombre de pages, pages des liens dans l'ordre, flèches comprises
		$renders = [
			[0, 3.0, [0, 1, 2, 2]],
			[4, 20.5, [0, 0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 20]],
			[2, 3.0, [0, 0, 1, 2]],
			[19, 20.0, [0, 14, 15, 16, 17, 18, 19]],
		];

		$url = HttpUi::setArgument(LIME_REQUEST, 'page', '{page}', FALSE);

		foreach($renders as [$page, $nPage, $pages]) {

			$h = TextUi::pagination($page, $nPage);

			preg_match_all('#href="([^"]*)" data-page="(\d+)"#', $h, $links, PREG_SET_ORDER);

			$this->assertEquals($pages, array_map(intval(...), array_column($links, 2)), 'pages proposées, page '.$page.' sur '.$nPage);

			foreach($links as [, $href, $linkPage]) {
				$this->assertEquals(str_replace('{page}', $linkPage, $url), html_entity_decode($href), 'adresse de la page '.$linkPage);
			}

			$this->assertTrue(str_contains($h, 'onsubmit="'.encode('Lime.Pagination.form('.json_encode($url).', this);').'"'), 'le champ « Aller à » envoie à la pagination, page '.$page.' sur '.$nPage);
			$this->assertTrue(preg_match('#<input [^>]*max="'.(int)ceil($nPage).'"[^>]*name="page"#', $h) === 1, 'le champ « Aller à » s\'arrête à la dernière page, page '.$page.' sur '.$nPage);

		}

		$this->assertEquals('', TextUi::pagination(0, 1.0), 'une seule page, pas de pagination');

	}

	public function testAjax() {

		$url = '/liste?filtre=1';

		$h = TextUi::pagination(4, 20.5, $url, 'Ajax.Query');

		preg_match_all('#href="([^"]*)" data-ajax="([^"]*)" data-ajax-method="get" data-ajax-class="Ajax\.Query" data-page="(\d+)"#', $h, $links, PREG_SET_ORDER);

		$this->assertEquals(substr_count($h, 'data-page="'), count($links));
		$this->assertTrue($links !== [], 'les liens de pages sont lus');

		foreach($links as [, $href, $ajax, $page]) {
			$this->assertEquals($url.'&page='.$page, html_entity_decode($href));
			$this->assertEquals($href, $ajax);
		}

		$this->assertTrue(str_contains($h, encode('Lime.Pagination.form('.json_encode($url.'&page={page}').", this, 'Ajax.Query');")));
		$this->assertFalse(str_contains($h, LIME_REQUEST));

		$plain = preg_replace('# data-ajax="[^"]*" data-ajax-method="get" data-ajax-class="Ajax\.Query"#', '', $h);
		$plain = str_replace(encode(", 'Ajax.Query'"), '', $plain);

		$this->assertEquals($this->neutralize(TextUi::pagination(4, 20.5, $url)), $this->neutralize($plain));

	}

	/**
	 * L'adresse d'une page reprend par défaut la requête reçue, que le serveur ne réencode pas : un guillemet qui y
	 * arrive brut ne ferme pas l'attribut, et le lien de tri d'un tableau suit la même règle.
	 */
	public function testAQuoteInTheRequestStaysInsideTheAttribute(): void {

		$url = '/liste?q="><img src=x onerror=alert(1)>';

		foreach([NULL, 'Ajax.Query'] as $ajaxClass) {

			$h = TextUi::pagination(0, 3.0, $url, $ajaxClass);

			$this->assertFalse(str_contains($h, '"><img'), 'pagination '.($ajaxClass ?? 'sans ajax').' : le guillemet reste dans l\'attribut');
			$this->assertTrue(str_contains($h, encode('q="><img src=x onerror=alert(1)>&page=1')), 'pagination '.($ajaxClass ?? 'sans ajax').' : l\'adresse est encodée, pas tronquée');

		}

		$search = new \Search();

		foreach([[$url, NULL], [NULL, $url]] as [$sortUrl, $sortAjax]) {

			$h = $search->linkSort('name', 'Nom', url: $sortUrl ?? '/liste', ajax: $sortAjax);

			$this->assertFalse(str_contains($h, '"><img'), 'tri '.($sortAjax === NULL ? 'href' : 'data-ajax').' : le guillemet reste dans l\'attribut');
			$this->assertTrue(str_contains($h, encode('onerror=alert(1)>&sort=name')), 'tri '.($sortAjax === NULL ? 'href' : 'data-ajax').' : l\'adresse est encodée, pas tronquée');

		}

	}

	/**
	 * Le navigateur décode l'attribut avant de jouer le script : une apostrophe, une barre oblique inverse ou un guillemet
	 * reçus dans l'adresse y restent du texte, et « Aller à » part à l'adresse reçue. Le script joué est celui que le
	 * formulaire rendu porte, relu par un analyseur HTML.
	 */
	public function testAQuoteInTheRequestStaysInsideTheScript(): void {

		foreach([
			'apostrophe' => '/liste?q=\');globalThis.played=true;//',
			'barre oblique inverse' => '/liste?q=\\\');globalThis.played=true;//',
			'guillemet' => '/liste?q=");globalThis.played=true;//',
		] as $label => $url) {

			foreach([NULL, 'Ajax.Query'] as $ajaxClass) {

				$form = \Dom\HTMLDocument::createFromString(TextUi::pagination(0, 3.0, $url, $ajaxClass), LIBXML_NOERROR)->querySelector('form[onsubmit]');

				if($this->assertTrue($form !== NULL, $label.' : le formulaire « Aller à » est rendu') === FALSE) {
					continue;
				}

				$result = $this->evalNode('
					const calls = [];
					const Lime = {Pagination: {form: (url, target, ajaxClass) => calls.push([url, ajaxClass ?? null])}};
					new Function("Lime", '.json_encode($form->getAttribute('onsubmit')).')(Lime);
					process.stdout.write(JSON.stringify({calls: calls, played: globalThis.played ?? false}));
				');

				$this->assertEquals([
					'calls' => [[$url.'&page={page}', $ajaxClass]],
					'played' => FALSE,
				], $result, $label.', '.($ajaxClass ?? 'sans ajax').' : « Aller à » part à l\'adresse reçue, et rien d\'autre ne se joue');

			}

		}

	}

	private function neutralize(string $h): string {
		return preg_replace(['#id="field-[a-z0-9]+"#', '# [a-z]+-label="[^"]*"#'], ['id="field"', ' {label}'], $h);
	}

}
?>
