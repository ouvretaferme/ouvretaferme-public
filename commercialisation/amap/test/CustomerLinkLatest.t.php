<?php
namespace amap;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * « Ajouter depuis mes clients » compte les adhérents à ajouter à chaque case. Le compte montré est celui des cases cochées,
 * quel que soit l'ordre des réponses, dans le panneau de la structure où elles l'ont été.
 *
 * Sans base : les clients sont faits à la main, le panneau et la pesée passent par l'interface.
 *
 * Lancement : dev/test package=amap file=CustomerLinkLatest
 */
class CustomerLinkLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testCountIsTheOneOfTheLastBox(): void {

		$this->assertEquals([['1', '2'], 'Ajouter 2 adhérents'], $this->play('
			click(getBox(1));
			click(getBox(2));
			await answer(1, answers.two);
			await answer(0, answers.one);
			return [requests[1].body.getAll("customers[]"), getSubmit()];
		'), 'le compte d\'une seule case, arrivé après, ne remplace pas celui des deux');

	}

	public function testCountStaysWithItsStructure(): void {

		$this->assertEquals(['Ajouter les adhérents'], $this->play('
			click(getBox(1));
			open(screens.other);
			await answer(0, answers.one);
			return [getSubmit()];
		'), 'le client coché dans la première structure ne se compte pas dans celle choisie depuis, où rien n\'est coché');

	}

	private function play(string $scenario): ?array {

		$eStructureAmap = new \structure\Structure(['id' => PHP_INT_MAX, 'name' => 'AMAP', 'logo' => NULL, 'defaultLogo' => NULL]);
		$eConfiguration = new Configuration(['formCapacity' => NULL]);

		$getProducer = fn(string $name) => new \structure\Structure(['id' => PHP_INT_MAX, 'name' => $name]);

		$getCustomers = fn(int ...$ids) => new \Collection(array_map(fn(int $id) => new \selling\Customer([
			'id' => $id, 'type' => \selling\Customer::PRIVATE, 'name' => 'Client '.$id, 'email' => NULL, 'groups' => []
		]), $ids));

		$getPanel = fn(string $name): string => new CustomerLinkUi()->create($eStructureAmap, $getProducer($name), 2, $getCustomers(1, 2), new \Collection(), $eConfiguration, 0)->body;

		$getAnswer = fn(int ...$ids): array => $this->getScreenAnswer('amap/customerLink', 'weigh', [
			'eStructure' => $eStructureAmap, 'eStructureProducer' => $getProducer('Le verger'), 'cStructure' => new \Collection([$eStructureAmap, $eStructureAmap]),
			'cCustomerSelected' => $getCustomers(...$ids), 'eConfiguration' => $eConfiguration, 'households' => 0
		]);

		return $this->playScreen(
			['commercialisation/amap/static/js/customerLink.js'],
			['first' => $getPanel('Le verger'), 'other' => $getPanel('Le potager')],
			['one' => $getAnswer(1), 'two' => $getAnswer(1, 2)],
			'
				const getBox = customer => get(`[name="customers[]"][value="${customer}"]`);
				const getSubmit = () => get(`[type="submit"]`).textContent;

				open(screens.first);
			'.$scenario
		);

	}

}
?>
