<?php
namespace dev;

/**
 * Une erreur garde ce que la requête portait, en-têtes compris, et n'importe quel visiteur les compose. Le
 * journal des erreurs s'ouvre sous le compte d'un administrateur : aucun texte d'une erreur, de ses données, de
 * ses paramètres ni de sa trace n'y sort en HTML.
 *
 * Lancement : dev/test package=dev file=ErrorMonitoringEscape
 */
class ErrorMonitoringEscapeTest extends \Test {

	const PAYLOAD = '<img src=x onerror=alert(1)>';

	/** Les colonnes de texte que l'écran montre. Les autres sont éprouvées aussi, sans y être attendues. */
	const DISPLAYED = ['message', 'code', 'file', 'mode', 'modeVersion', 'tag', 'method', 'request', 'server', 'browser', 'device', 'referer'];

	public function testNoTextOfAnErrorIsHtml(): void {

		$properties = array_filter(Error::model()->getProperties(), fn(string $property) => str_starts_with(Error::model()->getPropertyType($property), 'text'));

		$this->assertEquals([], array_values(array_diff(self::DISPLAYED, $properties)), 'chaque colonne attendue à l\'écran est un texte du module');

		foreach($properties as $property) {

			$html = $this->getScreen([$property => self::PAYLOAD]);

			$this->assertFalse(stripos($html, self::PAYLOAD), $property.' ne sort pas en HTML');

			if(in_array($property, self::DISPLAYED, TRUE)) {
				$this->assertTrue(stripos($html, encode(self::PAYLOAD)) !== FALSE, $property.' se lit en texte');
			}

		}

	}

	public function testNoParameterIsHtml(): void {

		$html = $this->getScreen(['cParameter' => new \Collection([
			new ErrorParameter(['type' => ErrorParameter::POST, 'name' => 'name '.self::PAYLOAD, 'value' => serialize('value '.self::PAYLOAD)]),
			new ErrorParameter(['type' => ErrorParameter::POST, 'name' => 'list', 'value' => serialize(['item '.self::PAYLOAD])]),
		])]);

		$this->assertFalse(str_contains($html, self::PAYLOAD), 'aucun paramètre ne sort en HTML');

		foreach(['name', 'value', 'item'] as $label) {
			$this->assertTrue(str_contains($html, encode($label.' '.self::PAYLOAD)), $label.' se lit en texte');
		}

	}

	public function testNoDataIsHtml(): void {

		$html = $this->getScreen(['data' => ['key '.self::PAYLOAD => ['nested '.self::PAYLOAD => 'value '.self::PAYLOAD]]]);

		$this->assertFalse(str_contains($html, self::PAYLOAD), 'aucune donnée ne sort en HTML');

		foreach(['key', 'nested', 'value'] as $label) {
			$this->assertTrue(str_contains($html, encode($label.' '.self::PAYLOAD)), $label.' se lit en texte');
		}

	}

	public function testNoTraceIsHtml(): void {

		$html = $this->getScreen(['cTrace' => new \Collection([
			new ErrorTrace(['file' => 'file '.self::PAYLOAD, 'line' => 1, 'class' => 'class '.self::PAYLOAD, 'function' => 'function '.self::PAYLOAD, 'arguments' => serialize(['argument '.self::PAYLOAD])]),
		])]);

		$this->assertFalse(str_contains($html, self::PAYLOAD), 'aucun pas de la trace ne sort en HTML');

		foreach(['file', 'class', 'function', 'argument'] as $label) {
			$this->assertTrue(str_contains($html, encode($label.' '.self::PAYLOAD)), $label.' se lit en texte');
		}

	}

	/** Une erreur ouverte se valide au glissé, avec ce que son bouton envoie ; une erreur validée ne glisse pas. */
	public function testOnlyAnOpenErrorIsClosedBySwipe(): void {

		$swipe = fn(string $icon, string $label, string $tone, string $attributes): string => '[glissé '.$attributes.']';
		$gesture = 'data-ajax="/dev/admin/:doStatus" post-id="1"';

		$html = $this->getScreen(['status' => Error::OPEN], $swipe);

		$this->assertTrue(str_contains($html, '[glissé '.$gesture.']'), 'une erreur ouverte se valide au glissé');
		$this->assertTrue(str_contains($html, '<a '.$gesture.' '), 'et par le bouton de son détail');

		$html = $this->getScreen(['status' => Error::CLOSE], $swipe);

		$this->assertFalse(str_contains($html, '[glissé'), 'une erreur validée ne glisse pas');
		$this->assertFalse(str_contains($html, $gesture), 'et n\'a plus de bouton');

	}

	private function getScreen(array $values, ?\Closure $swipe = NULL): string {

		return new ErrorMonitoringUi()->getErrors(new \Collection([
			new Error($values + [
				'id' => 1,
				'type' => Error::PHP,
				'code' => 'Other error',
				'message' => 'message',
				'app' => 'app',
				'data' => [],
				'file' => 'file',
				'line' => 1,
				'user' => new \user\User(),
				'mode' => 'http',
				'modeVersion' => NULL,
				'tag' => NULL,
				'method' => 'GET',
				'request' => '/',
				'createdAt' => '2026-12-22 10:00:00',
				'status' => Error::OPEN,
				'table' => NULL,
				'server' => NULL,
				'browser' => NULL,
				'device' => NULL,
				'referer' => NULL,
				'deprecated' => FALSE,
				'cTrace' => new \Collection(),
				'cParameter' => new \Collection(),
			]),
		]), [], \main\DesignUi::getFoldHead(...), \main\DesignUi::getCounter(...), $swipe ?? fn(string ...$action): string => '');

	}

}
?>
