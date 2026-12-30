<?php
namespace help;

/**
 * Le relais vers la lecture déclarée : ce que fait `LanguageModelLib::setModels()` avec ou sans elle.
 *
 * Lancement : dev/test package=help file=LanguageModelRelay
 */
class LanguageModelRelayTest extends \Test {

	/** Sans lecture déclarée, `setModels()` n'a rien à remplacer et ne déclare rien. */
	public function testNoRelayDeclared(): void {

		$property = new \ReflectionProperty(LanguageModelLib::class, 'relay');
		$saved = $property->getValue();
		$property->setValue(NULL, []);

		try {

			$this->assertFalse(LanguageModelLib::exists());

			LanguageModelLib::setModels([]);
			LanguageModelLib::setModels(NULL);
			$this->assertFalse(LanguageModelLib::exists(), 'setModels() sans lecture ne déclare rien');

		} finally {
			$property->setValue(NULL, $saved);
		}

	}

	/** `setModels()` passe ses déclarations telles quelles à la lecture déclarée. */
	public function testRelayPassesItsArguments(): void {

		$property = new \ReflectionProperty(LanguageModelLib::class, 'relay');
		$saved = $property->getValue();

		$received = [];
		$relay = [
			'setModels' => function(...$arguments) use(&$received) {
				$received[] = $arguments;
			},
		];

		$property->setValue(NULL, $relay);

		try {

			LanguageModelLib::setModels([]);
			LanguageModelLib::setModels(NULL);
			$this->assertEquals([[[]], [NULL]], $received);

		} finally {
			$property->setValue(NULL, $saved);
		}

	}

}
?>
