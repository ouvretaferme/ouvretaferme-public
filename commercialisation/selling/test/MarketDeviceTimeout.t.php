<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Le délai d'envoi de l'appareil (chantier caisse, lot L5b) : le serveur n'honore le jeton d'un ticket original que
 * dans `MarketDeviceLib::SEND_TIMEOUT`, et l'appareil le lit sur la page, la marque de la caisse comme le garde de la
 * déconnexion, qui envoie lui aussi la file. Une page qui ne le rend pas échoue à l'usage du délai, au lieu d'un délai
 * lu vide qui expirerait aussitôt et ferait passer chaque envoi pour une requête sans réponse. La marque porte aussi le
 * délai de l'envoi au TPE, `MarketDeviceLib::CHARGE_TIMEOUT`, plus long que celui des autres envois.
 *
 * La marque est rendue par `MarketDeviceUi::getMark()` et le garde par `MarketDeviceUi::getLogoutGuard()` : l'attribut
 * lu est un contrat entre le PHP et le JS.
 *
 * Lancement : dev/test package=selling file=MarketDeviceTimeout
 */
class MarketDeviceTimeoutTest extends \dev\TransactionTest {

	use \structure\StructureConnectionFixture;

	const SEND = LIME_DIRECTORY.'/commercialisation/selling/static/js/marketDeviceSend.js';
	const CHARGE = LIME_DIRECTORY.'/commercialisation/selling/static/js/marketDeviceCharge.js';
	const LOGOUT = LIME_DIRECTORY.'/commercialisation/selling/static/js/marketDeviceLogout.js';

	protected function getTransactionModel(): \ModuleModel {
		return \structure\Feature::model();
	}

	public function tearDown(): void {

		parent::tearDown();

		// Le mémo de `conf()` est une propriété de processus : la transaction ne l'annule pas
		\structure\FeatureLib::forget(new \structure\Structure(['id' => \structure\FixtureLib::F1]));

	}

	/** `$scenario` joué avec les vrais SellingMarketDeviceSend et SellingMarketDeviceCharge et le vrai garde, sur le nœud `input.node`. */
	protected function evaluate(string $scenario, array $node): mixed {

		return MarketCalculationLib::evaluateByNode('
			const input = JSON.parse(readFileSync(0, "utf8"));
			const attempt = callback => {
				try {
					return callback();
				} catch(error) {
					return "levé : " + error.message;
				}
			};
			'.$scenario.'
		', json_encode(['node' => $node], JSON_THROW_ON_ERROR), module: self::SEND, class: 'SellingMarketDeviceSend', setup: '
			Object.assign(context, {window: {addEventListener() {}}});
			vm.runInContext(readFileSync('.json_encode(self::CHARGE).', "utf8") + ";globalThis.SellingMarketDeviceCharge = SellingMarketDeviceCharge;", context);
			vm.runInContext(readFileSync('.json_encode(self::LOGOUT).', "utf8") + ";globalThis.SellingMarketDeviceLogout = SellingMarketDeviceLogout;", context);
		');

	}

	/** Le délai de la marque de la caisse est celui de son attribut, en secondes. */
	public function testMarkTimeoutComesFromTheAttribute(): void {

		$result = $this->evaluate('
			SellingMarketDeviceSend.readTimeout(input.node);
			emit(SellingMarketDeviceSend.timeout);
		', ['id' => 'market-device-mark', 'dataset' => ['sendTimeout' => '7']]);

		$this->assertEquals(7000, $result);

	}

	/** Le nœud d'identifiant `$id` de `$html`, tel que le script le lit. */
	private function getNode(string $html, string $id): ?array {

		$document = new \DOMDocument();
		$document->loadHTML('<meta charset="utf-8">'.$html, LIBXML_NOERROR);

		$element = $document->getElementById($id);

		if($element === NULL) {
			return NULL;
		}

		$dataset = [];

		foreach($element->attributes as $attribute) {

			if(str_starts_with($attribute->name, 'data-')) {
				$dataset[lcfirst(str_replace('-', '', ucwords(substr($attribute->name, 5), '-')))] = $attribute->value;
			}

		}

		return ['id' => $id, 'dataset' => $dataset];

	}

	/** La marque de la caisse rend les deux délais du serveur, et chacun se lit à sa place. */
	public function testMarkReadsTheServerTimeouts(): void {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);
		$eUser = \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR);

		if($this->assertDecorPresent($eStructure->notEmpty() and $eUser->notEmpty(), 'la structure F1 et son administrateur') === FALSE) {
			return;
		}

		// La marque lit l'offre de la structure (`Sale::acceptMarketOffline()`), comme la page qui la rend
		$this->openStructure($eStructure);

		// Sans build() : il aurait vérifié un marché à enregistrer, et celui-ci ne fait que se rendre
		$eSaleMarket = new Sale([
			'id' => 1,
			'structure' => $eStructure,
			'profile' => Sale::MARKET,
			'preparationStatus' => Sale::SELLING,
			'closed' => FALSE,
			'invoice' => new Invoice(),
			'marketSaleOnline' => FALSE,
			'marketDeviceEngaged' => FALSE,
			'marketOnlineOpened' => FALSE,
			'marketDeviceDrain' => FALSE,
			'marketDevicesOpen' => 0,
		]);

		$node = $this->getNode(new MarketDeviceUi()->getMark($eSaleMarket, $eUser, '', ['route' => '/decor/', 'unreached' => []]), 'market-device-mark');

		if($this->assertTrue($node !== NULL, 'la marque est rendue') === FALSE) {
			return;
		}

		$result = $this->evaluate('
			SellingMarketDeviceSend.readTimeout(input.node);
			context.SellingMarketDeviceCharge.readTerminal(input.node);
			emit({send: SellingMarketDeviceSend.timeout, charge: context.SellingMarketDeviceCharge.terminal.timeout});
		', $node);

		$this->assertEquals(['send' => MarketDeviceLib::SEND_TIMEOUT * 1000, 'charge' => MarketDeviceLib::CHARGE_TIMEOUT * 1000], $result, 'le délai des envois, et celui de l\'envoi au TPE');

	}

	/**
	 * Une requête de la caisse s'abandonne au délai des envois, sauf celle qui porte déjà le sien (`data-ajax-timeout`) :
	 * abandonner plus tôt un envoi au TPE rendrait la main pendant que le serveur essaie encore. Une vente qui se crée
	 * n'a pas de délai.
	 */
	public function testBoundedRequestKeepsItsOwnTimeout(): void {

		$result = $this->evaluate('
			class Query {

				fetchTimeout = null;

				url() {
					return this;
				}

				timeout(ms) {
					this.fetchTimeout = ms;
					return this;
				}

				fetch() {
					return this.fetchTimeout;
				}

			}

			SellingMarketDeviceSend.readTimeout(input.node);

			const Bounded = SellingMarketDeviceSend.getBounded(Query);

			emit({
				ordinary: new Bounded().url("/decor/doUpdate").fetch(),
				own: new Bounded().timeout(15000).url("/decor/doUpdate").fetch(),
				creation: new Bounded().url("/selling/market:doCreateSale").fetch()
			});
		', ['id' => 'market-device-mark', 'dataset' => ['sendTimeout' => '10']]);

		$this->assertEquals(['ordinary' => 10000, 'own' => 15000, 'creation' => NULL], $result);

	}

	/** La page de déconnexion rend le délai du serveur, et son garde le lit en se posant. */
	public function testLogoutPageReadsTheServerTimeout(): void {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		if($this->assertDecorPresent($eStructure->notEmpty(), 'la structure F1') === FALSE) {
			return;
		}

		// Le garde lit les fonctionnalités de la structure, comme la page de déconnexion qui la sert, et ne se rend
		// que pour une structure qui tient la caisse, que le décor n'allume pas
		$this->openStructure($eStructure);
		\structure\FeatureLib::updateFeature($eStructure, 'hasMarket', TRUE);

		$ccStructureUser = new \Collection([
			new \Collection([$eStructure]),
		]);

		$node = $this->getNode(MarketDeviceUi::getLogoutGuard(new \user\User(['id' => 3]), $ccStructureUser), 'market-device-logout');

		if($this->assertTrue($node !== NULL, 'le garde est rendu') === FALSE) {
			return;
		}

		$result = $this->evaluate('
			context.SellingMarketDeviceLogout.touch(input.node);
			emit(SellingMarketDeviceSend.timeout);
		', $node);

		$this->assertEquals(MarketDeviceLib::SEND_TIMEOUT * 1000, $result, 'le délai du serveur');

	}

	/**
	 * Sans l'attribut, le garde se pose sans lever, puisqu'une exception dans un `onrender` ferait tomber tous les
	 * suivants de la page, et c'est l'usage du délai qui lève : aucun envoi ne part avec un délai vide.
	 */
	public function testMissingTimeoutFailsWhereItIsUsed(): void {

		$result = $this->evaluate('
			emit({
				touch: attempt(() => { context.SellingMarketDeviceLogout.touch(input.node); return "posé"; }),
				timeout: attempt(() => SellingMarketDeviceSend.timeout)
			});
		', ['id' => 'market-device-logout', 'dataset' => ['user' => '3']]);

		$this->assertEquals([
			'touch' => 'posé',
			'timeout' => 'levé : SellingMarketDeviceSend : le délai d\'envoi n\'est pas lu (readTimeout())',
		], $result);

	}

	/**
	 * Passé Ajax.Query.LOCK_MAX, le navigateur rend un bouton resté sans réponse. Un geste qui attendrait encore la sienne
	 * partirait une seconde fois : l'envoi s'abandonne au plus tard à ce moment.
	 */
	public function testTheSendingEndsBeforeTheButtonComesBack(): void {

		$ajax = file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/ajax.js');

		if($this->assertTrue(preg_match('/static LOCK_MAX = (\d+);/', $ajax, $matches) === 1, 'ajax.js déclare LOCK_MAX en millisecondes') === FALSE) {
			return;
		}

		$this->assertTrue(MarketDeviceLib::SEND_TIMEOUT * 1000 <= (int)$matches[1], 'SEND_TIMEOUT, '.MarketDeviceLib::SEND_TIMEOUT.' s, ne dépasse pas LOCK_MAX, '.$matches[1].' ms');

	}

}
?>
