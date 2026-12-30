<?php
namespace thirdParty;

/**
 * `ThirdPartyLib::getAll()` : chaque en-tête cliquable de la liste des tiers la trie, dans les deux sens. Un tri que la
 * lecture n'admet pas retombe sans rien dire sur l'ordre par défaut, et le clic ne change rien.
 *
 * Le décor place les noms dans l'ordre inverse des raisons sociales : trier par l'un ne passe pas pour trier par l'autre.
 *
 * Lancement : dev/test package=thirdParty file=ThirdPartySort
 */
class ThirdPartySortTest extends \account\AccountingTest {

	public function testEachHeaderSortsTheList(): void {

		$token = 'zzTri '.uniqid();

		$first = $this->createThirdParty($token.' a', $token.' SARL z')['id'];
		$second = $this->createThirdParty($token.' b', $token.' SARL y')['id'];

		foreach([
			'name' => [$first, $second],
			'name-' => [$second, $first],
			'legalName' => [$second, $first],
			'legalName-' => [$first, $second],
			'id' => [$first, $second],
			'id-' => [$second, $first],
		] as $sort => $expected) {

			$cThirdParty = ThirdPartyLib::getAll(new \Search(['name' => $token], $sort));

			$this->assertEquals($expected, array_values($cThirdParty->getIds()), 'tri '.$sort);

		}

	}

	private function createThirdParty(string $name, string $legalName): ThirdParty {

		$fw = new \FailWatch();

		$eThirdParty = new ThirdParty();
		$eThirdParty->build(['name', 'legalName'], ['name' => $name, 'legalName' => $legalName]);

		$fw->validate();

		ThirdPartyLib::create($eThirdParty);

		return $eThirdParty;

	}

}
