<?php
namespace pass;

/**
 * La carte d'un abonnement à l'écran, que seul un prestataire sait rendre : le pendant de PassCardLib.
 *
 * Le prestataire se déclare en répondant à l'événement `getPassCardUi` par un observateur `ui/Pass.o.php` de son
 * package, qui rend sa classe, fille de PassCardProviderUi. Une installation en déclare au plus un. Sans
 * déclaration, rien ne s'affiche, et la page de la carte est déjà fermée (`Pass::acceptCard()`).
 *
 * Tests : `pass/test/CardEmpty.t.php`.
 */
class PassCardUi {

	use \Notifiable;

	private static ?array $passCard = NULL;

	/**
	 * @return class-string<PassCardProviderUi>|NULL
	 */
	public static function getProvider(): ?string {

		return array_first(self::$passCard ??= self::notifyProvider('getPassCardUi', PassCardProviderUi::class));

	}

	public static function getName(): string {

		$provider = self::getProvider();

		return ($provider === NULL) ? '' : $provider::getName();

	}

	public static function getForm(array $form, string $content): string {

		$provider = self::getProvider();

		return ($provider === NULL) ? '' : $provider::getForm($form, $content);

	}

	public static function getUnlinked(\structure\Structure $eStructure): string {

		$provider = self::getProvider();

		return ($provider === NULL) ? '' : $provider::getUnlinked($eStructure);

	}

}
?>
