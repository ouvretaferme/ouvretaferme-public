<?php
namespace shop;

/**
 * La mise en route refusée sur un nom déjà pris (lot 13) : une adresse de boutique, le nom d'un mode
 * supprimé, ou deux séries du même nom dans le parcours n'écrivent rien, ni boutique, ni mode, ni
 * date, et le refus se pose sur le champ qui l'a causé.
 *
 * Ces refus passent par un `DuplicateException` que `ShopLib::create()` et `ShopLib::start()` rattrapent
 * par `rollBack()`. Les modes que le décor a retirés avant l'envoi le restent (`openTestTransaction()`,
 * `framework/core/Module.php`).
 *
 * Lancement : dev/test package=shop file=ShopStartDuplicate
 */
class ShopStartDuplicateTest extends ShopStartFixtureTest {

	public function testDuplicateFqnWritesNoDate(): void {

		$eShopExisting = new Shop([
			'name' => 'Boutique déjà en place '.uniqid(),
			'fqn' => 'test-start-taken-'.uniqid(),
			'structure' => $this->eStructure,
			'type' => Shop::PRIVATE,
			'shared' => FALSE,
			'hasPoint' => FALSE
		]);

		// Sans build() : il jugerait l'adresse (fqn), le paiement et le partage que règle le gérant ; le test fixe des valeurs uniques et valides, et éprouve ce qu'on fait de la boutique, pas sa saisie
		ShopLib::create($eShopExisting);

		$input = $this->getInput($eShopExisting['fqn']);
		$datesBefore = Date::model()->whereDeliveryDate($input['deliveryDate'])->whereStructure($this->eStructure)->count();

		$fw = new \FailWatch();

		$action = $this->runPage($input);

		$this->assertEquals(\FailAction::class, get_class($action), 'une adresse déjà prise a été acceptée');
		$this->assertTrue($fw->has('Shop::fqn.duplicate'), (string)$fw);
		$this->assertEquals($datesBefore, Date::model()->whereDeliveryDate($input['deliveryDate'])->whereStructure($this->eStructure)->count(), 'une date a été écrite pour une boutique refusée');

	}

	public function testDuplicatePointNameWritesNothing(): void {

		$names = $this->withoutPoints();

		$this->assertTrue($names !== [], 'la structure de référence n\'a aucun mode : le cas ne peut pas se monter');

		$fqn = 'test-start-'.uniqid();
		$input = $this->getPointInput($fqn);
		$input['point']['name']['place-0'] = $names[0];

		$fw = new \FailWatch();

		$action = $this->runPage($input);

		$this->assertEquals(\FailAction::class, get_class($action), 'un nom déjà pris a été accepté');
		$this->assertEquals([['shop', 'Point::name.deleted', [], 'name[place-0]']], $fw->get(), 'le refus dit que ce nom est celui d\'un mode supprimé, et se pose sur la série');
		$this->assertTrue($this->getShopByFqn($fqn)->empty(), 'la boutique a été écrite malgré le refus de son mode');

	}

	public function testDuplicateNameBetweenSeriesWritesNothing(): void {

		$this->withoutPoints();

		$fqn = 'test-start-'.uniqid();
		$name = 'Place '.uniqid();

		$input = $this->getPointInput($fqn, [
			'point' => [
				'name' => ['place-0' => $name, 'place-1' => $name],
				'place' => ['place-0' => 'Saint-Alban', 'place-1' => 'Lyon'],
				'address' => ['place-0' => '12 rue des Augustins', 'place-1' => '1 place Bellecour'],
			],
		]);

		$fw = new \FailWatch();

		$action = $this->runPage($input);

		$this->assertEquals(\FailAction::class, get_class($action), 'deux séries du même nom ont été acceptées');
		$this->assertEquals([['shop', 'Point::name.duplicate', [], 'name[place-1]']], $fw->get(), 'le refus se pose sur la seconde série');
		$this->assertTrue($this->getShopByFqn($fqn)->empty(), 'la boutique a été écrite malgré le refus');
		$this->assertTrue(PointLib::getByStructure($this->eStructure)->empty(), 'le premier point a été écrit malgré le refus du second');

	}

}
