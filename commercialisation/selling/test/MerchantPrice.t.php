<?php
namespace selling;

/**
 * Ce que le pavé d'un article (`static/js/merchant.js`) écrit dans ses champs de prix, joué sous node : un prix
 * unitaire garde deux décimales au moins et jusqu'aux quatre qu'il porte, comme `MerchantUi` l'écrit au rendu du pavé.
 * La caisse sur appareil remplit le même pavé (`SellingMarketDeviceSale.fillMerchants()`) : un article au poids y
 * montrait « 4,5 » au lieu de « 4,50 » (glaçon de la tablette du 19/11).
 *
 * Lancement : dev/test package=selling file=MerchantPrice
 */
class MerchantPriceTest extends \Test {

	const MODULE = LIME_DIRECTORY.'/commercialisation/selling/static/js/merchant.js';

	public function testFormatInputPrice(): void {

		// merchant.js s'abonne au document en se chargeant
		$result = MarketCalculationLib::evaluateByNode('
			emit([4.5, 3, 0.755, 4.5678, 4.567, -0.15, "2.4", 1234.5].map(value => Merchant.formatInputPrice(value)));
		', '', module: self::MODULE, class: 'Merchant', setup: '
			context.document = {addEventListener: () => null, delegateEventListener: () => null};
		');

		$this->assertEquals(['4.50', '3.00', '0.755', '4.5678', '4.567', '-0.15', '2.40', '1234.50'], $result);

	}

	/** Une consigne se rend à un prix négatif : le signe s'écrit devant les euros, même quand elle vaut moins d'un euro. */
	public function testEntryValueKeepsItsSign(): void {

		$result = MarketCalculationLib::evaluateByNode('
			const node = {innerHTML: ""};
			context.qs = () => node;
			emit([4.5, 0.05, 0, -0.5, -0.05, -12.3].map(value => {
				Merchant.setEntryValue(1, "price", value);
				return node.innerHTML;
			}));
		', '', module: self::MODULE, class: 'Merchant', setup: '
			context.document = {addEventListener: () => null, delegateEventListener: () => null};
		');

		$this->assertEquals(['4,50', '0,05', '0,00', '-0,50', '-0,05', '-12,30'], $result);

	}

}
