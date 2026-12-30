<?php
namespace invoicing;

/**
 * Le duplicata PDF d'une facture électronique reçue (PdfUi) est rendu en HTML par le Chrome du serveur.
 * Les notes de la facture (BT-22) et les attributs de ses articles (BT-160) sont écrits par le
 * fournisseur et repris tels quels de la plateforme (SuperpdpBuilder) : ils n'atteignent le
 * document qu'échappés, et la donnée enregistrée reste celle de la plateforme.
 *
 * getDocumentBottom() est protégée : elle est appelée par réflexion plutôt qu'ouverte pour le test,
 * get() restant son seul appelant légitime.
 *
 * Lancement : dev/test package=invoicing file=PdfEscape
 */
class PdfEscapeTest extends \Test {

	const HTML = '<img src=x onerror=alert(1)>';

	private function getMentions(array $notes): string {

		$method = new \ReflectionMethod(PdfUi::class, 'getDocumentBottom');

		return $method->invoke(new PdfUi(), new Invoicing(['notes' => $notes]));

	}

	private function assertEscaped(string $html, string $value, string $where): void {

		$this->assertFalse(str_contains($html, $value), $where.' : la valeur n\'atteint jamais le document telle quelle');
		$this->assertTrue(str_contains($html, encode($value)), $where.' : elle y est échappée');

	}

	public function testNoteIsEscaped(): void {

		$this->assertEscaped($this->getMentions(['#AAI# '.self::HTML]), self::HTML, 'note AAI');

	}

	/** Une valeur de traitement attendu inconnue est rendue telle que la plateforme l'a donnée par TranslationUi::noteProcessing(). */
	public function testUnknownProcessingNoteIsEscaped(): void {

		$this->assertEscaped($this->getMentions(['#BAR# '.self::HTML]), self::HTML, 'note BAR inconnue');

	}

	/** Une valeur connue reste traduite : l'échappement ne la remplace pas. */
	public function testKnownProcessingNoteIsTranslated(): void {

		$html = $this->getMentions(['#BAR# B2B']);

		$this->assertTrue(str_contains($html, encode(TranslationUi::noteProcessing('B2B'))), 'la note BAR connue est traduite : '.$html);

	}

	public function testLineAttributeIsEscaped(): void {

		$details = new PdfUi()->getLineDetails(new Line([
			'attributes' => [
				['name' => self::HTML, 'value' => 'Oui'],
				['name' => 'Origine', 'value' => self::HTML],
			],
		]));

		$this->assertEquals(2, count($details), 'contrôle du décor : un détail par attribut');
		$this->assertEscaped($details[0], self::HTML, 'nom d\'attribut');
		$this->assertEscaped($details[1], self::HTML, 'valeur d\'attribut');

	}

}
?>
