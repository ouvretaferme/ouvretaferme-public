<?php
namespace shop;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La référence qui ouvre une commande de boutique depuis un courriel.
 *
 * Elle était l'identifiant de la commande chiffré (`CryptLib::encrypt()`, un AES-CBC sans
 * authentification) : un client qui reconnaît le clair de sa propre référence réécrit celle de
 * n'importe quelle autre commande de la même livraison, et ouvre le panier d'un autre, avec son nom et
 * ce qu'il a commandé. La démonstration de la réécriture est dans `main\CryptSignatureTest`.
 *
 * Elle est signée depuis le 2026-09-22, et préfixée, le secret `user` servant aussi au lien de
 * vérification d'adresse. Depuis le 2026-12-06, une référence chiffrée reçoit le refus d'une référence
 * inconnue, celle d'un courriel déjà envoyé comme celle qu'on forge : le repli qui l'acceptait laissait
 * encore ouvrir la commande d'un autre client.
 *
 * Décor : la structure 7 de `CatalogFixtureTest`, une boutique, une livraison à venir et deux
 * commandes, celle du client et celle d'un autre. Tout est posé dans la transaction de la méthode.
 *
 * Lancement : dev/test package=shop file=SaleReference
 */
class SaleReferenceTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new DateModel();
	}

	private function createDate(Shop $eShop, int $days): Date {

		$cOffer = new \Collection();

		$cOffer[] = new \catalog\Offer([
			'catalog' => new \catalog\Catalog(),
			'product' => $this->getProduct(),
			'price' => 3.0,
			'priceInitial' => NULL
		]);

		$eDate = new Date([
			'shop' => $eShop,
			'type' => Date::PRIVATE,
			'structure' => $this->eStructure,
			'status' => Date::ACTIVE,
			'orderStartAt' => date('Y-m-d H:i:s', strtotime(($days - 4).' day')),
			'orderEndAt' => date('Y-m-d H:i:s', strtotime(($days - 1).' day')),
			'deliveryDate' => date('Y-m-d', strtotime($days.' day')),
			'points' => [],
			'catalogs' => NULL,
			'source' => 'date-direct',
			'cOffer' => $cOffer
		]);

		DateLib::create($eDate);

		return $eDate;

	}

	private function createShopSale(Shop $eShop, Date $eDate): \selling\Sale {

		return parent::createSale(new \selling\Customer(), [
			'shop' => $eShop,
			'shopDate' => $eDate,
			'shopShared' => FALSE,
			'preparationStatus' => \selling\Sale::CONFIRMED,
			'deliveredAt' => $eDate['deliveryDate']
		]);

	}

	private function read(string $reference): \selling\Sale {

		[$eSaleReference, ] = SaleLib::getWriteSaleForDate($this->getFixtureShop(), $this->getFixtureDate(), $reference);

		return $eSaleReference;

	}

	private function assertRefused(string $reference, string $message): void {

		$refused = FALSE;

		try {
			SaleLib::getWriteSaleForDate($this->getFixtureShop(), $this->getFixtureDate(), $reference);
		} catch(\NotExpectedAction $e) {
			$refused = TRUE;
		}

		$this->assertTrue($refused, $message);

	}

	private Shop $eShopFixture;
	private Date $eDateFixture;

	private function getFixtureShop(): Shop {
		return $this->eShopFixture;
	}

	private function getFixtureDate(): Date {
		return $this->eDateFixture;
	}

	private function createFixture(): \selling\Sale {

		$this->eShopFixture = $this->createShop('Boutique de référence '.uniqid());
		$this->eDateFixture = $this->createDate($this->eShopFixture, 3);

		return $this->createShopSale($this->eShopFixture, $this->eDateFixture);

	}

	public function testSignedReferenceIsRead(): void {

		$eSale = $this->createFixture();

		$this->assertEquals($eSale['id'], $this->read(SaleLib::getReference($eSale))['id'], 'la commande s\'ouvre par sa référence signée');

	}

	public function testRewrittenReferenceIsRefused(): void {

		$eSale = $this->createFixture();
		$eSaleOther = $this->createShopSale($this->getFixtureShop(), $this->getFixtureDate());

		$reference = SaleLib::getReference($eSale);

		$this->assertRefused(str_replace('shopSale:'.$eSale['id'].':', 'shopSale:'.$eSaleOther['id'].':', $reference), 'une commande réécrite sous la signature d\'origine est refusée');

		$last = substr($reference, -1);
		$this->assertRefused(substr($reference, 0, -1).($last === '0' ? '1' : '0'), 'une signature altérée d\'un caractère est refusée');

		$this->assertRefused('nimportequoi', 'une référence qui n\'est ni signée ni chiffrée est refusée');

	}

	/** Le secret `user` sert aussi au lien de vérification d'adresse : seul le préfixe les sépare. */
	public function testEmailHashIsNotAReference(): void {

		$this->createFixture();

		$this->assertRefused(\user\EmailLib::computeHash($this->getUser()), 'un lien de vérification d\'adresse, signé sous le même secret, ne vaut pas comme référence de commande');

	}

	/** Une référence chiffrée des courriels envoyés avant la signature reçoit le refus d'une référence inconnue. */
	public function testLegacyEncryptedReferenceIsRefused(): void {

		$eSale = $this->createFixture();

		$this->assertRefused('nimportequoi', 'une référence inconnue est refusée');
		$this->assertRefused(\main\CryptLib::encrypt($eSale['id'], 'user'), 'une référence chiffrée, comme celles des courriels déjà envoyés, reçoit le même refus');

		$this->assertEquals($eSale['id'], $this->read(SaleLib::getReference($eSale))['id'], 'la référence signée de la même commande l\'ouvre');

	}

	/**
	 * Le lien d'un e-mail trop ancien, ou forgé, mène à la page de la boutique qui dit qu'aucune commande n'est retrouvée,
	 * sans rien dire de la commande qu'il visait. Le lien signé ouvre la commande.
	 */
	public function testConfirmationSaysNoOrderForAnUnreadableReference(): void {

		$eSale = $this->createFixture();

		$open = fn(array $input) => $this->replayPage('shop/public', '/shop/public/{fqn}/{date}/confirmation', 'GET', new \user\User(), [
			'fqn' => $this->eShopFixture['fqn'],
			'date' => (string)$this->eDateFixture['id'],
		] + $input);

		$getPath = fn(?\Throwable $thrown) => ($thrown instanceof \ViewAction) ? new \ReflectionProperty(\ViewAction::class, 'path')->getValue($thrown) : $this->describeThrown($thrown);

		foreach($this->getUnreadable($eSale) as $reference) {
			$this->assertEquals(':confirmationEmpty', $getPath($open(['reference' => $reference])), 'aucune commande retrouvée');
		}

		$thrown = $open(['reference' => SaleLib::getReference($eSale)]);

		$this->assertTrue($thrown instanceof \ViewAction and $getPath($thrown) !== ':confirmationEmpty', 'la référence signée ouvre la commande ('.$this->describeThrown($thrown).')');

	}

	/** Des références que la boutique n'a pas signées : inventée, chiffrée comme celle d'un ancien e-mail, signée pour un autre usage. */
	private function getUnreadable(\selling\Sale $eSale): array {
		return ['nimportequoi', \main\CryptLib::encrypt($eSale['id'], 'user'), \user\EmailLib::computeHash($this->getUser())];
	}

	/** Le même lien, posé sur la page de la boutique, l'ouvre sans la commande qu'il visait. Le lien signé la reprend. */
	public function testShopOpensWithoutAnUnreadableReference(): void {

		$eSale = $this->createFixture();

		$input = ['fqn' => $this->eShopFixture['fqn'], 'date' => (string)$this->eDateFixture['id']];

		$open = function(string $name, string $reference) use($input): array {

			$data = new \stdClass();
			$thrown = $this->replayPage('shop/public', $name, 'GET', new \user\User(), $input + ['reference' => $reference], data: $data);

			$this->assertTrue($thrown instanceof \ViewAction, $name.' s\'ouvre ('.$this->describeThrown($thrown).')');

			return [$data->saleReference ?? NULL, ($data->eSaleWriteReference ?? new \selling\Sale())['id'] ?? NULL];

		};

		foreach(['/shop/public/{fqn}', '/shop/public/{fqn}/{date}'] as $name) {

			foreach($this->getUnreadable($eSale) as $reference) {
				$this->assertEquals([NULL, NULL], $open($name, $reference), 'la boutique s\'ouvre sans commande à modifier');
			}

			$signed = SaleLib::getReference($eSale);

			$this->assertEquals([$signed, $eSale['id']], $open($name, $signed), 'la référence signée reprend la commande');

		}

	}

	/**
	 * Au panier, une référence illisible ramène à la boutique et n'écrit rien : lue comme absente, elle ferait passer une
	 * seconde commande au client qui croit modifier la sienne.
	 */
	public function testBasketComesBackToTheShop(): void {

		$eSale = $this->createFixture();

		$input = ['fqn' => $this->eShopFixture['fqn'], 'date' => (string)$this->eDateFixture['id']];

		$getUrl = function(string $method, string $page, string $reference) use($input): ?string {

			$thrown = ($method === 'GET') ?
				$this->replayPage('shop/public', '/shop/public/{fqn}/{date}/'.$page, 'GET', new \user\User(), $input + ['reference' => $reference]) :
				$this->replayPage('shop/public', '/shop/public/{fqn}/{date}/'.$page, 'POST', new \user\User(), ['products' => []], $input + ['reference' => $reference]);

			return ($thrown instanceof \RedirectAction) ? new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown) : $this->describeThrown($thrown);

		};

		$shop = ShopUi::dateUrl($this->eShopFixture, $this->eDateFixture);

		$getSales = fn() => \selling\Sale::model()
			->select('id', 'preparationStatus')
			->whereShopDate($this->eDateFixture)
			->getCollection()
			->makeArray(fn($eSale) => [$eSale['id'], $eSale['preparationStatus']]);

		$sales = $getSales();

		$this->assertEquals([[$eSale['id'], \selling\Sale::CONFIRMED]], $sales, 'le décor porte la commande du client');

		foreach([['GET', 'panier'], ['POST', ':getBasket'], ['POST', ':doCreateSale'], ['POST', ':doUpdateSale'], ['POST', ':doCancelCustomer']] as [$method, $page]) {

			foreach($this->getUnreadable($eSale) as $reference) {
				$this->assertEquals($shop, $getUrl($method, $page, $reference), $page.' ramène à la boutique');
			}

		}

		$this->assertEquals($sales, $getSales(), 'aucune commande créée, modifiée ni annulée');

		$this->assertDiffer($shop, $getUrl('GET', 'panier', SaleLib::getReference($eSale)), 'la référence signée garde le panier ouvert');

	}

	/**
	 * Brèche fermée (chantier 15b, lot L6h, relevée par la passe sécurité de L6g) : sur l'IV d'un jeton `user`
	 * dont il connaît le clair, une de ses anciennes références ou n'importe quel autre, un client forge la
	 * référence chiffrée de n'importe quelle commande, tant que l'identifiant tient dans un bloc. Il lisait alors
	 * la commande d'un autre client, et la modifiait dans une boutique anonyme. La référence forgée reçoit le
	 * refus d'une référence inconnue.
	 */
	public function testForgedLegacyReferenceIsRefused(): void {

		$eSale = $this->createFixture();
		$eSaleOther = $this->createShopSale($this->getFixtureShop(), $this->getFixtureDate());

		$block = fn(string $value): string => $value.str_repeat(chr(16 - strlen($value)), 16 - strlen($value));

		$forge = function(string $known, string $target) use($block): string {
			$raw = base64_decode(\main\CryptLib::encrypt($known, 'user'));
			return base64_encode((substr($raw, 0, 16) ^ $block($known) ^ $block($target)).substr($raw, 16));
		};

		$target = (string)$eSaleOther['id'];

		// Depuis sa propre référence, puis depuis un clair d'une autre longueur : le bourrage se réécrit avec
		foreach([(string)$eSale['id'], '123'] as $known) {

			$forged = $forge($known, $target);

			// Le forgeage tient : le clair visé se lit sous le secret, et seul le retrait du repli le bloque
			$this->assertEquals($target, \main\CryptLib::decrypt($forged, 'user'), 'la référence forgée depuis « '.$known.' » se déchiffre en l\'identifiant d\'une autre commande sans le secret');

			$this->assertRefused($forged, 'la référence forgée depuis « '.$known.' » reçoit le refus d\'une référence inconnue');

		}

	}

}
?>
