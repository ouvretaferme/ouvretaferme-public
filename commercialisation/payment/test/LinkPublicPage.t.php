<?php
namespace payment;

require_once __DIR__.'/PartnerProviderFixture.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La page où le prestataire ramène après un paiement (`/paiement`) et l'état qu'elle interroge (`/paiement:status`), pour
 * une vente, une facture et une cagnotte. Une personne qui revient avant l'avis de paiement attend au lieu de lire que la
 * page n'existe pas (relevé le 2026-12-23), et ce qu'elle lit n'apprend rien du lien à qui tient son adresse.
 *
 * - Tant que le lien n'est pas payé, actif, expiré ou retiré : l'attente, et un état qui ne répond rien.
 * - Payé : l'état ramène sur la page, qui montre le paiement.
 * - Cagnotte dont une nouvelle recharge retire le lien, avant l'ouverture ou pendant l'attente : la même attente, puis le
 *   paiement une fois l'avis reçu.
 * - Référence altérée ou absente : refusée par les deux routes. La signature elle-même est éprouvée par `LinkPublicReference`.
 *
 * L'écran d'une place de formation est celui de `DateEnrollmentPayment`, et son état celui de `DateEnrollmentSeller`.
 * La vue est rendue comme par le navigateur, sans son gabarit. La surveillance elle-même (`PaymentLink.watch()`) n'est
 * pas jouée ici.
 *
 * Décor : Ferme des Quatre Saisons (`FixtureLib::F1`) reliée au prestataire des tests (`PartnerProviderFixture`), une
 * vente, sa facture et des liens posés par le test. Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=payment file=LinkPublicPage
 */
class LinkPublicPageTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	/** Un montant qu'aucun autre texte de la page ne contient. */
	private const AMOUNT = 37.46;
	private const AMOUNT_TEXT = '37,46';

	private const INVOICE_NUMBER = 'zzFA-0042';

	protected function getTransactionModel(): \ModuleModel {
		return new PaymentModel();
	}

	public function setUp(): void {

		parent::setUp();

		PartnerProviderFixture::install(Link::STRIPE);
		PartnerProviderFixture::link($this->eStructure);
		PartnerLib::clearCache();

	}

	public function tearDown(): void {

		parent::tearDown();

		PartnerLib::clearCache();

		$this->assertEquals([], PartnerProviderFixture::getRefused(), 'le test n\'appelle le prestataire que pour ce qu\'il sait faire sans lui');
		PartnerProviderFixture::uninstall();

	}

	/** Chaque lien que l'avis peut encore régler, retiré ou expiré par le geste du produit. */
	public function testLinkThatCanStillBePaidWaits(): void {

		$eSale = $this->createSaleSold();

		$eLinkExpired = $this->createLink(Link::SALE, $eSale);
		LinkLib::expire($eLinkExpired);
		$this->assertEquals(Link::EXPIRED, $this->getStatus($eLinkExpired), 'décor : le lien est expiré');

		$eLinkInactive = $this->createLink(Link::SALE, $eSale);
		LinkLib::delete($eLinkInactive);
		$this->assertEquals(Link::INACTIVE, $this->getStatus($eLinkInactive), 'décor : le lien est retiré de la vente');

		$eInvoice = $this->createInvoice($eSale);

		if($this->assertDecorPresent($eInvoice->notEmpty(), 'une facture de la vente') === FALSE) {
			return;
		}

		$eLinkInvoiceInactive = $this->createLink(Link::INVOICE, $eSale, $eInvoice);
		LinkLib::delete($eLinkInvoiceInactive);

		$eLinkWalletExpired = $this->createLink(Link::WALLET, $eSale);
		LinkLib::expire($eLinkWalletExpired);

		foreach([
			'une vente' => $this->createLink(Link::SALE, $eSale),
			'une vente, lien expiré' => $eLinkExpired,
			'une vente, lien retiré' => $eLinkInactive,
			'une facture' => $this->createLink(Link::INVOICE, $eSale, $eInvoice),
			'une facture, lien retiré' => $eLinkInvoiceInactive,
			'une cagnotte' => $this->createLink(Link::WALLET, $eSale),
			'une cagnotte, lien expiré' => $eLinkWalletExpired,
		] as $label => $eLink) {

			$html = $this->getPage($eLink);

			$this->assertTrue($this->isWaiting($html, $eLink), $label.' : la page attend l\'avis du prestataire');
			$this->assertEquals([], $this->getDisclosed($html, $eSale, $eInvoice), $label.' : rien du lien ne se lit avant le paiement');

			$thrown = $this->replayRoute('/paiement:status', $eLink);
			$this->assertTrue($thrown instanceof \VoidAction, $label.' : l\'état ne répond rien, reçu '.$this->describeThrown($thrown));

		}

	}

	/** L'avis reçu pendant l'attente ramène sur la page, qui montre ce qui est payé : le témoin de ce que l'attente tait. */
	public function testPaidLinkShowsItsPayment(): void {

		$eSale = $this->createSaleSold();
		$eInvoice = $this->createInvoice($eSale);

		if($this->assertDecorPresent($eInvoice->notEmpty(), 'une facture de la vente') === FALSE) {
			return;
		}

		foreach([
			'une vente' => [$this->createLink(Link::SALE, $eSale), ['montant', 'structure', 'vente']],
			'une facture' => [$this->createLink(Link::INVOICE, $eSale, $eInvoice), ['montant', 'structure', 'facture']],
			'une cagnotte' => [$this->createLink(Link::WALLET, $eSale), ['montant', 'structure']],
		] as $label => [$eLink, $shown]) {

			$this->assertTrue($this->replayRoute('/paiement:status', $eLink) instanceof \VoidAction, $label.' : avant l\'avis, l\'état ne répond rien');

			// Sans l'avis du prestataire, dont chaque connecteur éprouve l'écriture : seul compte ici le statut qu'il pose
			Link::model()->update($eLink, ['status' => Link::PAID, 'paidAt' => \Clock::datetime()]);

			$this->assertEquals($this->getUrl($eLink), $this->getRedirect($eLink), $label.' : l\'avis reçu, l\'état ramène sur la page du même lien');

			$html = $this->getPage($eLink);

			$this->assertFalse($this->isWaiting($html, $eLink), $label.' : la page n\'attend plus');
			$this->assertEquals($shown, $this->getDisclosed($html, $eSale, $eInvoice), $label.' : le paiement s\'affiche');

			$beforeButton = strstr($html, '<a href="/"', TRUE);

			if($this->assertDecorPresent($beforeButton !== FALSE, 'le bouton qui ramène à l\'accueil') === FALSE) {
				return;
			}

			$this->assertEquals($shown, $this->getDisclosed($beforeButton, $eSale, $eInvoice), $label.' : ce qui est payé se lit avant de quitter la page');

		}

	}

	/** Le lien d'une cagnotte retiré avant que la page s'ouvre : l'avis peut encore le régler, la page attend. */
	public function testWalletLinkDisabledBeforeOpening(): void {

		$eSale = $this->createSaleSold();
		$eLink = $this->createLink(Link::WALLET, $eSale);

		LinkLib::deleteWalletByCustomer($eSale['customer']);
		$this->assertEquals(Link::INACTIVE, $this->getStatus($eLink), 'décor : une nouvelle recharge retire le lien');

		$this->assertWaitsThenShowsPayment($eLink, $eSale);

	}

	/** Le même retrait pendant que la page attend : l'attente continue jusqu'à l'avis. */
	public function testWalletLinkDisabledWhileWaiting(): void {

		$eSale = $this->createSaleSold();
		$eLink = $this->createLink(Link::WALLET, $eSale);

		$html = $this->getPage($eLink);

		$this->assertTrue($this->isWaiting($html, $eLink), 'la page attend');
		$this->assertTrue($this->replayRoute('/paiement:status', $eLink) instanceof \VoidAction, 'et l\'état ne répond rien');

		LinkLib::deleteWalletByCustomer($eSale['customer']);
		$this->assertEquals(Link::INACTIVE, $this->getStatus($eLink), 'décor : une nouvelle recharge retire le lien');

		$this->assertEquals($html, $this->getPage($eLink), 'le retrait ne change rien à la page');

		$this->assertWaitsThenShowsPayment($eLink, $eSale);

	}

	/** Une vente supprimée retire son lien et ne se lit plus : la page s'ouvre quand même. */
	public function testLinkOfDeletedSaleWaits(): void {

		$eSale = $this->createSaleSold(\selling\Sale::CONFIRMED);
		$eLink = $this->createLink(Link::SALE, $eSale);

		\selling\SaleLib::delete($eSale);
		$this->assertFalse(\selling\Sale::model()->exists($eSale), 'décor : la vente est supprimée');

		$this->assertTrue($this->isWaiting($this->getPage($eLink), $eLink), 'la page attend');

	}

	public function testUnknownReferenceIsRefused(): void {

		$eLink = $this->createLink(Link::SALE, $this->createSaleSold());
		$reference = LinkLib::getPublicReference($eLink);

		foreach(['/paiement', '/paiement:status'] as $route) {

			foreach([
				'altérée' => ['id' => $reference.'x'],
				'absente' => [],
			] as $label => $input) {

				$thrown = $this->replayPage('payment/public', $route, 'GET', new \user\User(), $input);
				$this->assertTrue($thrown instanceof \NotExistsAction, $route.', référence '.$label.' : refusée, reçu '.$this->describeThrown($thrown));

			}

		}

	}

	/** La référence ouvre la page d'un paiement à qui la lit : elle n'entre pas dans le journal des erreurs. */
	public function testReferenceIsHiddenFromTheErrorLog(): void {

		$this->assertEquals('zz', \dev\ErrorPhpLib::hideSecret('get', 'id', 'zz'), 'témoin : un identifiant se lit au journal');

		\Page::includeFile(\Package::getPath('payment').'/page/public.p.php');

		try {
			$this->assertEquals(\dev\ErrorPhpLib::HIDDEN_VALUE, \dev\ErrorPhpLib::hideSecret('get', 'id', 'zz'), 'la page cache le sien');
		} finally {
			\dev\ErrorPhpLib::resetHiddenParameters();
		}

	}

	/** Un lien de cagnotte retiré : l'attente sans rien en dire, puis le paiement une fois l'avis reçu. */
	private function assertWaitsThenShowsPayment(Link $eLink, \selling\Sale $eSale): void {

		$html = $this->getPage($eLink);

		$this->assertTrue($this->isWaiting($html, $eLink), 'retiré, la page attend l\'avis');
		$this->assertEquals([], $this->getDisclosed($html, $eSale), 'rien du lien ne s\'y lit');

		$thrown = $this->replayRoute('/paiement:status', $eLink);
		$this->assertTrue($thrown instanceof \VoidAction, 'l\'état ne répond rien, reçu '.$this->describeThrown($thrown));

		// Sans l'avis du prestataire, dont chaque connecteur éprouve l'écriture : seul compte ici le statut qu'il pose
		Link::model()->update($eLink, ['status' => Link::PAID, 'paidAt' => \Clock::datetime()]);

		$this->assertEquals($this->getUrl($eLink), $this->getRedirect($eLink), 'l\'avis reçu, l\'état ramène sur la page');

		$html = $this->getPage($eLink);

		$this->assertFalse($this->isWaiting($html, $eLink), 'la page n\'attend plus');
		$this->assertEquals(['montant', 'structure'], $this->getDisclosed($html, $eSale), 'le paiement s\'affiche');

	}

	/** La page interroge l'état de ce lien : la surveillance démarre à son affichage, sur l'adresse de cet état. */
	private function isWaiting(string $html, Link $eLink): bool {

		return (
			str_contains($html, 'onrender="PaymentLink.watch(this)"') and
			str_contains($html, 'data-url="/paiement:status?id='.encode(urlencode(LinkLib::getPublicReference($eLink))).'"')
		);

	}

	/** Ce que le texte de la page dit du lien, hors des adresses, dont la référence signée porte des chiffres. */
	private function getDisclosed(string $html, \selling\Sale $eSale, \selling\Invoice $eInvoice = new \selling\Invoice()): array {

		$text = html_entity_decode(strip_tags($html));

		$values = [
			'montant' => self::AMOUNT_TEXT,
			'structure' => $this->eStructure['name'],
			'vente' => 'n°'.$eSale['document'],
		];

		if($eInvoice->notEmpty()) {
			$values['facture'] = self::INVOICE_NUMBER;
		}

		return array_keys(array_filter($values, fn(string $value) => str_contains($text, $value)));

	}

	private function replayRoute(string $route, Link $eLink): \Throwable {
		return $this->replayPage('payment/public', $route, 'GET', new \user\User(), ['id' => LinkLib::getPublicReference($eLink)]);
	}

	private function getUrl(Link $eLink): string {
		return '/paiement?id='.urlencode(LinkLib::getPublicReference($eLink));
	}

	/** L'adresse où l'état ramène, ou ce qu'il a levé d'autre. */
	private function getRedirect(Link $eLink): string {

		$thrown = $this->replayRoute('/paiement:status', $eLink);

		return ($thrown instanceof \RedirectAction)
			? new \ReflectionProperty($thrown, 'url')->getValue($thrown)
			: $this->describeThrown($thrown);

	}

	/**
	 * Le contenu de la page tel que sa vue le pose. Une vue s'enregistre sous son nom dans un registre du processus, où un
	 * second chargement se refuse : le fichier se charge sur un registre vide, que le test rend ensuite.
	 */
	private function getPage(Link $eLink): string {

		$thrown = $this->replayRoute('/paiement', $eLink);

		if($thrown instanceof \ViewAction === FALSE) {
			return $this->describeThrown($thrown);
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		$views = new \ReflectionProperty(\View::class, 'views');
		$viewsInitial = $views->getValue();
		$views->setValue(NULL, []);

		try {

			require \Package::getFileFromUri('payment/public', 'view');

			$view = $views->getValue()['/paiement'];
			$template = new \BaseTemplate();

			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

			return $template->header;

		} finally {
			$views->setValue(NULL, $viewsInitial);
		}

	}

	private function getStatus(Link $eLink): string {
		return Link::model()->whereId($eLink)->getValue('status');
	}

	private function createSaleSold(string $preparationStatus = \selling\Sale::DELIVERED): \selling\Sale {

		$eSale = $this->createSale(properties: ['preparationStatus' => $preparationStatus]);
		$this->createItem($eSale);

		return \selling\SaleLib::getById($eSale['id']);

	}

	private function createInvoice(\selling\Sale $eSale): \selling\Invoice {

		$eInvoice = \selling\InvoiceLib::getNew($this->eStructure, \selling\Invoice::FINAL);

		$eInvoice->merge([
			'customer' => $eSale['customer'],
			'status' => \selling\Invoice::CONFIRMED,
			'cSale' => new \Collection([$eSale]),
			'sales' => [$eSale['id']],
		]);

		// Sans build() : il jugerait la saisie du formulaire de facture, que le décor pose déjà complète
		\selling\InvoiceLib::create($eInvoice);

		if($eInvoice->exists() === FALSE) {
			return new \selling\Invoice();
		}

		// Le numéro naît avec le PDF (`InvoiceLib::generate()`), que le test n'imprime pas
		\selling\Invoice::model()->update($eInvoice, ['number' => self::INVOICE_NUMBER]);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/** Le lien de cette vente, de sa facture ou de la cagnotte de son client, selon la source. */
	private function createLink(string $source, \selling\Sale $eSale, \selling\Invoice $eInvoice = new \selling\Invoice()): Link {

		$eLink = new Link([
			'source' => $source,
			'sale' => ($source === Link::SALE) ? $eSale : new \selling\Sale(),
			'invoice' => $eInvoice,
			'customer' => $eSale['customer'],
			'structure' => $this->eStructure,
			'partner' => Link::STRIPE,
			'amountIncludingVat' => self::AMOUNT,
			'validUntil' => date('Y-m-d', \Clock::shift('now + 5 days')),
			'status' => Link::ACTIVE,
		]);

		// Sans build() ni `LinkLib::create()`, qui jugeraient le montant contre la vente et la connexion de la structure :
		// le test ne porte que sur ce que la page montre d'un lien qui existe
		Link::model()->insert($eLink);

		return LinkLib::getById($eLink['id']);

	}

}
?>
