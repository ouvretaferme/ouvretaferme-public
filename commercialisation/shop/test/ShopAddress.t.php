<?php
namespace shop;

/**
 * L'adresse publique d'une boutique se lit telle qu'elle est écrite, et une adresse qui ne peut pas exister ne trouve
 * rien : la colonne est en ASCII, et MySQL lève quand on la compare à une lettre accentuée.
 *
 * Une majuscule est admise dans l'adresse d'une boutique (`Filter::check('fqn')`), au contraire de celle d'un groupe.
 *
 * Décor : la boutique collective de `ShopSharedFixtureTest`, dans sa transaction.
 *
 * Lancement : dev/test package=shop file=ShopAddress
 */
class ShopAddressTest extends ShopSharedFixtureTest {

	public function testAddress(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eShop = $this->createSharedShop();

		Shop::model()->update($eShop, ['fqn' => 'zzRecette-Adresse']);

		$this->assertEquals($eShop['id'], ShopPublicLib::getByAddress('zzRecette-Adresse', NULL)['id'] ?? NULL, 'une adresse à majuscules');
		$this->assertEquals($eShop['id'], ShopPublicLib::getByAddress(NULL, $eShop['id'])['id'] ?? NULL, 'la boutique par son identifiant');

		$this->assertTrue(ShopPublicLib::getByAddress('zzRecette-Adressé', NULL)->empty(), 'une adresse accentuée');
		$this->assertTrue(ShopPublicLib::getByAddress(NULL, NULL)->empty(), 'ni adresse ni identifiant');
		$this->assertTrue(ShopPublicLib::getRedirect('zzRecette-Adressé')->empty(), 'une ancienne adresse accentuée');

	}

}
?>
