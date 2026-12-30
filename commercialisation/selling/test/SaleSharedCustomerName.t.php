<?php
namespace selling;

/**
 * La liste des ventes d'une boutique collective, regroupée par client, écrit le nom du client du
 * collectif en texte. Ce nom vient du prénom et du nom du compte qui a commandé
 * (`CustomerLib::getNameFromUser()`), saisis librement, et `Customer::getName()` le rend tel quel :
 * l'écran de la structure qui tient la boutique exécutait le script qu'un inscrit y avait posé.
 *
 * Aucune écriture en base.
 *
 * Lancement : dev/test package=selling file=SaleSharedCustomerName
 */
class SaleSharedCustomerNameTest extends \Test {

	public function testSharedCustomerNameIsEscaped(): void {

		$eCustomer = new Customer([
			'id' => 1,
			'name' => '<script>alert(1)</script> Martin',
			'type' => Customer::PRIVATE,
			'destination' => Customer::INDIVIDUAL,
		]);

		$cSale = new \Collection([
			1 => new Sale(['id' => 1, 'sharedCustomer' => $eCustomer]),
		]);
		$cSale->setDepth(1);

		$cxSale = new \Collection([1 => $cSale]);
		$cxSale->setDepth(2);

		// Seule la ligne du groupe est jugée : les lignes de vente demandent une vente complète
		$ui = new class extends SaleUi {

			protected function getSalesForList(\shop\Shop $eShop, \shop\Date $eDate, \Collection $cSale): string {
				return '';
			}

			public function group(\Collection $cxSale): string {
				return $this->getGroupForList(new \shop\Shop(), new \shop\Date(), $cxSale, ['customer'], 5);
			}

		};

		$html = $ui->group($cxSale);

		$this->assertTrue(str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt; Martin'), 'le nom du client s\'écrit en texte');
		$this->assertTrue(str_contains($html, '<script>') === FALSE, 'aucune balise du nom n\'atteint la page');

	}

}
