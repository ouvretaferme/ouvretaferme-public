<?php
namespace selling;

/**
 * Ce que la vente déclare au canal des écrans qui relisent (`\api\LiveLib`) : les faits d'un marché qu'un écran de sa
 * caisse relit, chacun sous le marché qu'il touche, que l'écran demande par `marketDevice:changes`.
 */
class ApiObserverLib {

	// Une vente en cours partagée par un poste, transférée, reprise, close ou rendue avec son poste
	const LIVE_MARKET_DRAFTS = 'selling.market.draftsChanged';

	// Une vente du marché créée, supprimée ou dont l'état change, et le marché lui-même, clôturé ou rouvert
	const LIVE_MARKET_SALES = 'selling.market.salesChanged';

	// Un poste de caisse pris, rendu ou déclaré perdu
	const LIVE_MARKET_DEVICES = 'selling.market.devicesChanged';

	/**
	 * Le marché se relit par `market/{id}`, sous sa structure.
	 *
	 * @return array<string, string>
	 */
	public static function getLiveTypes(): array {

		return [
			self::LIVE_MARKET_DRAFTS => 'market',
			self::LIVE_MARKET_SALES => 'market',
			self::LIVE_MARKET_DEVICES => 'market',
		];

	}

}
?>
