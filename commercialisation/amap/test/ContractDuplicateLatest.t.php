<?php
namespace amap;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * « Dupliquer ce contrat » redit sous la période saisie les distributions que la copie tiendra : celles de la dernière
 * période, quel que soit l'ordre des réponses.
 *
 * Sans base : le contrat est fait à la main, le panneau et la phrase passent par l'interface.
 *
 * Lancement : dev/test package=amap file=ContractDuplicateLatest
 */
class ContractDuplicateLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testTermsAreTheOnesOfTheLastPeriod(): void {

		$getDistributions = fn(string ...$dates): \Collection => new \Collection(array_map(
			fn(string $date) => new Distribution(['holderStatus' => DistributionHolder::ACTIVE, 'shopDate' => new \shop\Date(['deliveryDate' => $date])]),
			$dates
		));

		$panel = new ContractUi()->duplicate(
			new Contract(['id' => PHP_INT_MAX, 'name' => 'Paniers', 'profile' => Contract::SEASON_BASKET, 'paymentMode' => Contract::WALLET, 'producer' => new Producer(['producer' => new \structure\Structure()])]),
			new Contract(['name' => 'Paniers', 'startAt' => '2027-01-07', 'endAt' => '2027-06-24', 'paymentMode' => Contract::WALLET]),
			$getDistributions('2027-01-07')
		);

		$getAnswer = fn(string ...$dates): array => $this->getScreenAnswer('amap/contract', 'getDuplicateTerms', ['cDistribution' => $getDistributions(...$dates), 'eContractCopy' => new Contract()]);

		$this->assertEquals([['2027-03-04', '2027-03-18'], '3 jeudis, du 4 mars au 18 mars 2027'], $this->playScreen(
			['commercialisation/amap/static/js/contract.js'],
			['duplicate' => $panel->body],
			['january' => $getAnswer('2027-01-07', '2027-01-14'), 'march' => $getAnswer('2027-03-04', '2027-03-11', '2027-03-18')],
			'
				open(screens.duplicate);
				type(get(`[name="startAt"]`), "2027-03-04");
				type(get(`[name="endAt"]`), "2027-03-18");
				await answer(1, answers.march);
				await answer(0, answers.january);

				const asked = new URL(requests[1].url, "https://www.dev").searchParams;

				return [[asked.get("startAt"), asked.get("endAt")], get("#amap-contract-duplicate-terms").textContent];
			'
		), 'les distributions de la première période, arrivées après, ne remplacent pas celles de la période saisie en dernier');

	}

}
?>
