<?php
namespace mail;

/**
 * L'avertissement que l'envoi d'un e-mail lève quand le test a fermé le réseau (`\util\CurlLib::setLocked()`), déclaré par
 * les tests qui le provoquent.
 *
 * Il commence par le nom du fournisseur en service, lu du produit : l'installation qui n'a ni connecteur d'envoi ni
 * serveur SMTP refuse le même e-mail sous un autre nom.
 *
 * Un trait, pour les tests qui n'ont pas le même parent. Il vit hors d'un `.t.php`, que le lanceur instancierait
 * (`TestLib::browse()`) : chaque fichier qui en fait `use` le charge d'abord par `require_once`.
 */
trait RefusedMailFixture {

	/** Avant l'envoi, dans chaque méthode de test qui le provoque, et dans elles seules (`\Test::expectWarning()`). */
	protected function expectRefusedMail(): void {

		// L'envoi et ce texte tirent chacun leur fournisseur : ils ne s'accordent que tant qu'un seul connecteur est actif,
		// ce que garde `Provider.t.php`
		$provider = ProviderLib::choose(MailSetting::$activeProviders, ProviderLib::getProviders());

		$this->expectWarning($provider.' mail error with mail #');

	}

}
?>
