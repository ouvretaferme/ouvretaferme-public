<?php
namespace dev;

/**
 * Un retour à la ligne compte pour un caractère dans une saisie, comme au compteur du champ (form.js), alors que le
 * formulaire l'envoie en « \r\n ». Un texte que l'écran donnait à la limite était refusé en `propriete.check`.
 *
 * La colonne éprouvée est `UserAvatarUpload.reasonText`, `?text16(1, 500)`, remplie par un champ de plusieurs lignes.
 * Aucun de ces tests ne touche la base : `build()` ne fait que valider et poser la valeur.
 *
 * Lancement : dev/test package=dev file=LineBreak
 */
class LineBreakTest extends \Test {

	const LIMIT = 500;

	private function build(string $reasonText, ?string $origin = NULL): array {

		$fw = new \FailWatch();

		$eUserAvatarUpload = new \user\UserAvatarUpload();
		$eUserAvatarUpload->build(['reasonText'], ['reasonText' => $reasonText], new \PropertyList('update', $origin));

		return [$fw->has('UserAvatarUpload::reasonText.check'), $eUserAvatarUpload['reasonText'] ?? NULL];

	}

	public function testATextAtTheLimitIsAcceptedWhateverItsLines(): void {

		$this->assertEquals([1, self::LIMIT], \user\UserAvatarUpload::model()->getPropertyRange('reasonText'), 'la borne que les cas supposent');

		// 249 lignes d'une lettre et une dernière de deux : 500 au compteur, 749 dans l'envoi
		$sent = str_repeat("a\r\n", 249).'ab';
		$expected = str_repeat("a\n", 249).'ab';

		$this->assertEquals(self::LIMIT, mb_strlen($expected));

		$this->assertEquals([FALSE, $expected], $this->build($sent), 'le formulaire');
		$this->assertEquals([FALSE, $expected], $this->build($sent, 'api'), 'l\'API');
		$this->assertEquals([FALSE, $expected], $this->build($expected), 'un texte qui n\'a que des « \n » ne change pas');

	}

	public function testATextOverTheLimitIsRefused(): void {

		$this->assertEquals([TRUE, NULL], $this->build(str_repeat("a\r\n", 249).'abc'), '501 au compteur');

	}

	public function testOnlyATextIsRewritten(): void {

		foreach(['text8', '?text8', 'text16', 'text24', 'text32', 'textFixed', ['text8', 1, 500]] as $mask) {
			$this->assertEquals("a\n\nb", $this->normalize($mask, "a\r\n\r\nb"), json_encode($mask));
		}

		$this->assertEquals("a\rb", $this->normalize('text8', "a\rb"), 'un « \r » seul ne se retire pas, il collerait deux mots');

		// Un binaire se garde à l'octet, un json et un editor ont leur propre lecture
		foreach(['binary8', 'json', 'editor16', 'enum'] as $mask) {
			$this->assertEquals("a\r\nb", $this->normalize($mask, "a\r\nb"), $mask);
		}

	}

	public function testAValueThatIsNotATextIsLeftToTheCheck(): void {

		$this->assertEquals(["a\r\nb"], $this->normalize('text8', ["a\r\nb"]));
		$this->assertEquals(NULL, $this->normalize('?text8', NULL));

	}

	private function normalize(string|array $mask, mixed $value): mixed {

		\Filter::normalize($mask, $value);

		return $value;

	}

}
?>
