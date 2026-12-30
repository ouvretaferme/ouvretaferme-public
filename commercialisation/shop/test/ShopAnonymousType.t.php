<?php
namespace shop;

/**
 * Une boutique passée aux prix professionnels perd la commande sans compte.
 *
 * L'option ne se règle que pour une boutique aux prix particuliers, et sa case quitte le formulaire avec eux : rien ne
 * la vidait au changement de type, et la boutique professionnelle continuait de prendre des commandes sans compte.
 *
 * Lancement : dev/test package=shop file=ShopAnonymousType
 */
class ShopAnonymousTypeTest extends ShopPageFixtureTest {

	public function testProShopLeavesAnonymous(): void {

		$eShop = $this->createShop();

		// Sans build(), qui ne change rien à la valeur : l'état de départ est celui d'une boutique qui a coché l'option
		$eShop['anonymous'] = TRUE;
		ShopLib::update($eShop, ['anonymous']);

		$this->assertTrue(ShopLib::getById($eShop['id'])['anonymous'], 'contrôle : la boutique de particuliers accepte la commande sans compte');

		// Le formulaire des réglages, tel qu'il poste un changement de type
		$eShop = ShopLib::getById($eShop['id']);
		$eShop['oldFqn'] = $eShop['fqn'];

		$fw = new \FailWatch();

		$eShop->build(['type'], ['type' => Shop::PRO]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('type refusé : '.json_encode($fw->get())));

		ShopLib::update($eShop, ['type']);

		$eShopRead = ShopLib::getById($eShop['id']);

		$this->assertEquals(Shop::PRO, $eShopRead['type'], 'contrôle : la boutique passe aux prix professionnels');
		$this->assertFalse($eShopRead['anonymous'], 'une boutique professionnelle ne prend pas de commande sans compte');

	}

}
?>
