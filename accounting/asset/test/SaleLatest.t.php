<?php
namespace asset;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * « Écriture de vente » calcule les écritures au taux de TVA que l'on tape, une fois la frappe finie. Elles sont celles du
 * dernier taux, même tapé pendant le calcul du premier.
 *
 * Sans base : l'immobilisation et ses écritures sont construites à la main, le panneau et la réponse passent par l'interface.
 *
 * Lancement : dev/test package=asset file=SaleLatest
 */
class SaleLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testOperationsAreTheOnesOfTheLastRate(): void {

		$this->assertEquals([['5.5', '20'], TRUE], $this->play('
			type(get(`[name="vatRate"]`), "5.5");
			await wait(500);
			type(get(`[name="vatRate"]`), "20");
			await wait(500);
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [getRates(), get("#asset-sale-table").textContent.includes("200,00")];
		'), 'un taux tapé pendant le calcul du premier se calcule aussi, et ses écritures restent affichées');

	}

	public function testRateIsAskedOnceItIsTyped(): void {

		$this->assertEquals([['5.5']], $this->play('
			["5", "5.", "5.5"].forEach(value => type(get(`[name="vatRate"]`), value));
			await wait(1000);
			return [getRates()];
		'), 'un taux tapé d\'une traite ne se demande qu\'une fois, entier');

	}

	public function testPastedRateIsAsked(): void {

		$this->assertEquals([['5.5']], $this->play('
			type(get(`[name="vatRate"]`), "20");
			await wait(100);
			get(`[name="vatRate"]`).value = "5.5";
			emit(get(`[name="vatRate"]`), "input");
			await wait(1000);
			return [getRates()];
		'), 'un taux collé à la souris, sans aucune touche, se calcule à la place de celui qu\'on tapait');

	}

	private function play(string $scenario): ?array {

		$getOperations = fn(float $vat): array => [
			'sale' => new \Collection([
				new \journal\Operation(['accountLabel' => '44571000', 'description' => 'TVA collectée', 'type' => \journal\Operation::CREDIT, 'amount' => $vat]),
			]),
			'settlement' => new \Collection(),
		];

		$eAsset = new Asset([
			'id' => PHP_INT_MAX, 'description' => 'Tracteur', 'endedDate' => '2026-06-30', 'amountSold' => 1000.0, 'isSaleTaxable' => TRUE,
			'acquisitionVat' => TRUE, 'thirdParty' => new \thirdParty\ThirdParty(), 'accountLabel' => '21540000', 'grant' => NULL,
		]);

		$panel = new RegisterUi()->sale(new \structure\Structure(['id' => PHP_INT_MAX]), $eAsset, 0.0, $getOperations(0.0));
		$getAnswer = fn(float $vat): array => $this->getScreenAnswer('asset/index', 'calculateSale', ['saleOperations' => $getOperations($vat)]);

		return $this->playScreen(
			['accounting/asset/static/js/asset.js'],
			['sale' => $panel->dialogOpen.$panel->body.$panel->dialogClose],
			['first' => $getAnswer(55.0), 'last' => $getAnswer(200.0)],
			'
				const getRates = () => requests.map(({body}) => body.get("vatRate"));
				open(screens.sale);
				'.$scenario
		);

	}

}
?>
