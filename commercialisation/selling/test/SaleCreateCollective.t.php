<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * « Nouvelle vente » pour un client collectif passe la main à son propre formulaire (`sale:create`), qui part du même
 * endroit : la date de boutique, le catalogue ou le panier d'où l'on venait. L'adresse les porte, sans quoi le
 * formulaire propose toute la gamme aux prix de base.
 *
 * Lancement : dev/test package=selling file=SaleCreateCollective
 */
class SaleCreateCollectiveTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	public function testTheOriginIsKept(): void {

		$customer = (string)$this->getCustomerOther()['id'];

		foreach([[], ['catalog' => '12'], ['shopDate' => '34'], ['basket' => '56']] as $origin) {

			$this->assertEquals(
				['structure' => (string)$this->eStructure['id'], 'customer' => $customer] + $origin,
				$this->getRedirection(['customer' => $customer] + $origin),
				'origine '.json_encode($origin)
			);

		}

	}

	public function testAnUnknownArgumentIsDropped(): void {

		$customer = (string)$this->getCustomerOther()['id'];

		$this->assertEquals(
			['structure' => (string)$this->eStructure['id'], 'customer' => $customer],
			$this->getRedirection(['customer' => $customer, 'inconnu' => '1']),
			'un argument que le formulaire ne lit pas ne suit pas'
		);

	}

	/** Les arguments de l'adresse où la page renvoie. */
	private function getRedirection(array $input): array {

		$thrown = $this->replayPage('selling/sale', 'createCollection', 'GET', \user\ConnectionLib::getOnline(), ['structure' => (string)$this->eStructure['id']] + $input);

		$this->assertEquals(\RedirectAction::class, get_class($thrown), 'le client collectif part vers son formulaire');

		$url = (string)new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown);
		parse_str((string)parse_url($url, PHP_URL_QUERY), $arguments);

		return $arguments;

	}

}
?>
