<?php
namespace editor;

/**
 * Une valeur de texte enrichi se stocke dans l'enveloppe `<main>`, et l'API la rend telle quelle : un
 * client qui renvoie ce qu'il a lu la soumet donc déjà enveloppée. `XmlLib::fromHtml()` l'enveloppait
 * une seconde fois, et la réparation rangeait l'enveloppe intérieure dans un paragraphe.
 *
 * Lancement : dev/test package=editor file=XmlEnvelope
 */
class XmlEnvelopeTest extends \Test {

	public function testAStoredValueSubmittedAgainIsUnchanged(): void {

		$stored = new XmlLib()->fromHtml('<p>Bonjour <b>toi</b></p><ul><li>un</li></ul>');

		$this->assertEquals('<main><p>Bonjour <b>toi</b></p><ul><li>un</li></ul></main>', $stored, 'témoin : la valeur stockée porte une enveloppe');

		[$again, $repairs] = $this->convert($stored);

		$this->assertEquals($stored, $again, 'renvoyée, la valeur stockée revient à l\'identique');
		$this->assertEquals([], $repairs, 'sans réparation : '.implode(' | ', $repairs));

	}

	public function testOnlyAWholeEnvelopeIsRemoved(): void {

		$this->assertEquals('<main><p>a</p><p>b</p></main>', new XmlLib()->fromHtml('<p>a</p><p>b</p>'), 'sans enveloppe, la valeur reçoit la sienne');

		// Réparées ensemble comme avant, notice comprise : seule une enveloppe entière se retire
		[$sideBySide, $repairs] = $this->convert('<main><p>a</p></main><main><p>b</p></main>');

		$this->assertTrue(str_contains($sideBySide, 'a') and str_contains($sideBySide, 'b') and substr_count($sideBySide, '<main>') === 1, 'deux enveloppes côte à côte ne perdent rien et n\'en laissent qu\'une : '.$sideBySide);
		$this->assertEquals(1, count($repairs), 'et passent par la réparation');

	}

	/** La valeur convertie, et les notices de réparation qu'elle a levées. */
	private function convert(string $value): array {

		$repairs = [];

		set_error_handler(function(int $errno, string $message) use(&$repairs): bool {
			$repairs[] = $message;
			return TRUE;
		}, E_USER_NOTICE);

		try {
			return [new XmlLib()->fromHtml($value), $repairs];
		} finally {
			restore_error_handler();
		}

	}

}
?>
