<?php
namespace preaccounting;

/**
 * Ce que les listes de la précomptabilité gardent en passant en cartes au téléphone, où la tête du tableau et la roue
 * d'un rang ne se voient plus : le geste qui ignore une ligne, le nom du champ d'un compte, y compris dans la réponse qui
 * réécrit sa cellule, la case qui coche tous les produits et les critères de leur recherche.
 *
 * Ce que chaque largeur montre se juge dans le navigateur : le test ne lit que le contenu rendu.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=preaccounting file=PhoneImports
 */
class PhoneImportsTest extends AssetPurchaseFixtureTest {

	private const ACCOUNT_ASSET = '2154';

	/**
	 * Une vente sans règlement et le règlement d'une facture électronique s'ignorent par le menu du rang et par le glissé,
	 * qui envoient la même ligne à la même action et demandent la même confirmation. Bugs nommés : le glissé ignore autre
	 * chose que le menu, et la carte d'une facture électronique, qui n'a pas de client, ne dit pas de quoi elle parle.
	 */
	public function testPendingLineIsIgnoredByBothGestures(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$today = \Clock::date();
		$month = date('Y-m', strtotime(\Clock::month().'-01 - 1 MONTH'));

		$this->setClock($month.'-15 10:00:00');

		$eSale = $this->createSaleWithItems([[110.00, 5.5]], ['deliveredAt' => $month.'-15'], withPayment: FALSE);

		// Vendue, et sans facture du produit derrière elle : son règlement n'a ni vente ni client
		$eInvoicing = $this->createInvoicingIn(55.00, 5.5, ['direction' => \invoicing\Invoicing::OUT, 'date' => $month.'-15', 'seller' => new \thirdParty\ThirdParty(), 'buyer' => $this->getThirdParty()]);
		$ePayment = $this->createPaymentOnInvoicing($eInvoicing, 55.00, new \bank\Cashflow(), ['paidAt' => $month.'-15']);

		$this->setClock($today.' 10:00:00');

		$data = new \stdClass();

		$this->assertEquals(\ViewAction::class, $this->executePageAction('@/import/ventes:regulariser', ['month' => $month], 'GET', $data), 'la page du mois échu s\'ouvre');

		if($this->assertDecorPresent($data->cSale->contains(fn(\selling\Sale $e) => $e->is($eSale)), 'une vente livrée sans règlement, à régulariser') === FALSE) {
			return;
		}

		if($this->assertDecorPresent($data->cPayment->contains(fn(\payment\Payment $e) => ($e->is($ePayment) and $e['source'] === \payment\Payment::INVOICING)), 'le règlement d\'une facture électronique, à régulariser') === FALSE) {
			return;
		}

		// Ignorer une ligne demande le droit d'écrire
		$this->setAdminOnline();

		$h = new PreaccountingUi()->pending($data->eStructure, $data->summary, $data->month, $data->cPayment, $data->cSale, $data->cRegister, $data->cPaymentBySale);

		$this->checkIgnoredByBothGestures($h, 'doIgnoreSaleAccounting', $eSale);
		$this->checkIgnoredByBothGestures($h, 'doIgnoreAccounting', $ePayment);

		$this->assertEquals(1, $this->query($h, '//td[normalize-space(.)="'.$eSale['customer']->getName().'"]')->length, 'le client nomme la vente une fois');

		$this->assertEquals(1, $this->query($h, '//tr[.//a[contains(@data-ajax, "doIgnoreAccounting") and @post-id="'.$ePayment['id'].'"]]//a[contains(., "'.$eInvoicing['number'].'")]')->length, 'la ligne d\'une facture électronique dit son numéro');

	}

	private function checkIgnoredByBothGestures(string $h, string $action, \Element $e): void {

		$gestures = [];

		foreach($this->query($h, '//a[contains(@data-ajax, "'.$action.'") and @post-id="'.$e['id'].'"]') as $node) {
			$gestures[] = [$node->getAttribute('data-ajax'), $node->getAttribute('data-confirm')];
		}

		$this->assertEquals(2, count($gestures), 'le menu et le glissé ignorent la ligne, '.$action);
		$this->assertEquals(1, count(array_unique($gestures, SORT_REGULAR)), 'par la même action et la même question, '.$action);

	}

	/**
	 * Le champ du compte d'un article acheté porte son nom, à l'écran des comptes comme à celui des natures, où une ligne de
	 * groupe a deux champs et la tête du groupe le sien. La réponse d'un choix réécrit ce contenu seul : le nom part avec
	 * lui. Bug nommé : un champ sans libellé après une réponse, ou un libellé qui ouvre le champ d'un autre.
	 */
	public function testPurchaseAccountFieldIsNamed(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		try {
			$this->checkPurchaseAccountField();
		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

	private function checkPurchaseAccountField(): void {

		$eStructure = $this->getStructureAccounting();

		$eLine = new \invoicing\Line([
			'id' => 42,
			'accountNumber' => NULL,
			'proposal' => NULL,
		]);

		if($this->assertDecorPresent(PurchaseLib::getState($eLine) === PurchaseLib::TO_CHOOSE and $eStructure->canManageAccounting() and $eStructure['eFinancialYear']->acceptAccountingWrite(), 'un article sans compte, sous le droit de le choisir') === FALSE) {
			return;
		}

		$h = new PurchaseUi()->getAccountContent($eStructure, $eLine, [], date('Y-m-01'), FALSE);

		$this->checkFieldsAreNamed($h, ['doChooseAccount'], 'un article');

		$eLineNature = new \invoicing\Line([
			'id' => 42,
			'accountNumber' => NULL,
			'state' => PurchaseLib::TO_CHOOSE,
			'choice' => NULL,
			'share' => NULL,
		]);

		$ui = new PurchaseUi();

		$this->checkFieldsAreNamed($ui->getNatureContent($eStructure, $eLineNature, [], date('Y-m-01'), inSet: TRUE), ['doChooseAccount', 'doChooseAccount'], 'une ligne de groupe, dans le groupe et hors de lui');
		$this->checkFieldsAreNamed($ui->getNatureSetContent($eStructure, ['key' => '1|a', 'number' => 2, 'amount' => 800.0, 'accountNumber' => NULL, 'accountNumbers' => [], 'asset' => FALSE], []), ['doChooseSet'], 'la tête d\'un groupe');

	}

	/**
	 * Le fournisseur et la facture se lisent au premier bien de chaque facture, y compris quand deux factures du même
	 * fournisseur se suivent. Bug nommé : la seconde facture passe pour la suite de la première.
	 */
	public function testEachInvoiceOpensItsOwnRun(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setAccountingMode(\financialYear\FinancialYear::ACCOUNTING);
		$this->setHasVat(TRUE);

		$lines = [[self::ACCOUNT_ASSET, 1200.00, ['name' => 'Tronçonneuse']], [self::ACCOUNT_ASSET, 720.00, ['name' => 'Débroussailleuse']]];

		[$eInvoicingFirst, ] = $this->createPurchase($lines, NULL);
		[$eInvoicingSecond, ] = $this->createPurchase($lines, NULL);

		if($this->assertDecorPresent($eInvoicingFirst['seller']->is($eInvoicingSecond['seller']), 'deux factures du même fournisseur') === FALSE) {
			return;
		}

		$from = $this->getDocumentMonth();

		$this->import($from);

		$runs = [];

		foreach(PurchaseLib::getAssetsByMonth($this->getStructureAccounting(), $this->getFinancialYear(), $from, date('Y-m-t', strtotime($from))) as $eOperation) {
			if($eOperation['eInvoicing']->is($eInvoicingFirst) or $eOperation['eInvoicing']->is($eInvoicingSecond)) {
				$runs[] = [$eOperation['eInvoicing']['id'], $eOperation['isFollowup']];
			}
		}

		$this->assertEquals([[$eInvoicingFirst['id'], FALSE], [$eInvoicingFirst['id'], TRUE], [$eInvoicingSecond['id'], FALSE], [$eInvoicingSecond['id'], TRUE]], $runs, 'chaque facture ouvre sa suite');

	}

	/** Le champ d'un article vendu garde son nom dans la réponse qui le rend avec le compte choisi. */
	public function testSaleAccountFieldIsNamedAfterChoice(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$h = new SaleAccountUi()->getAccountCorrection($this->getStructureAccounting(), 'item-42', ['columns' => [], 'items' => [42 => TRUE], 'lines' => []], NULL, new \account\Account(), date('Y-m-01'));

		$this->checkFieldsAreNamed($h, ['doChooseAccount'], 'un article vendu');
		$this->assertEquals(1, $this->query($h, '//form//input[@name="targetItems[]" and @value="42"]')->length, 'le champ est celui de cet article');

	}

	/**
	 * La barre des produits cochés coche aussi toute la liste ; celle des articles vendus garde sa case dans la tête. Bug
	 * nommé : la case vise une autre liste que celle des produits, et ne coche rien.
	 */
	public function testBatchSelectsAllProducts(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eProduct = $this->createProduct('Radis sans compte', withAccount: FALSE);
		$h = $this->getProducts(new \Collection([$eProduct['id'] => $eProduct]));

		$select = $this->query($h, '//label[normalize-space(.)="'.s("Tout sélectionner").'"]//input[@type="checkbox"]');
		$this->assertEquals(1, $select->length, 'les produits');

		preg_match('/\[data-batch="([^"]+)"\]/', $select->item(0)?->getAttribute('oninput') ?? '', $matches);

		$this->assertEquals(1, $this->query($h, '//*[@data-batch="'.($matches[1] ?? '').'"]//input[@name="batch[]" and @value="'.$eProduct['id'].'"]')->length, 'la case vise la liste qui porte le produit');

		$this->assertEquals(0, $this->query(new PreaccountingUi()->getBatch($this->getStructureAccounting(), 'item'), '//label')->length, 'les articles');

	}

	/** Chaque critère de la recherche des produits porte son nom, dans l'ordre de ses champs. */
	public function testProductSearchFieldsAreNamed(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$h = $this->getProducts(new \Collection());

		foreach(['profile' => s("Type"), 'name' => s("Nom du produit"), 'plant' => s("Espèce")] as $name => $label) {
			$this->assertEquals($label, trim($this->query($h, '//label[@for=//*[@name="'.$name.'"]/@id]')->item(0)?->textContent ?? ''), 'le nom du critère '.$name);
		}

		$this->assertEquals('Radis', $this->query($h, '//input[@name="name"]')->item(0)?->getAttribute('value'), 'le critère cherché reste dans son champ');

	}

	private function getProducts(\Collection $cProduct): string {

		\session\SessionLib::set('preAccountingProductTab', '');

		$search = new \Search(['from' => date('Y-m-01'), 'to' => date('Y-m-t'), 'profile' => NULL, 'name' => 'Radis', 'plant' => NULL]);

		return new PreaccountingUi()->products($this->getStructureAccounting(), $cProduct, new \Collection(), [], $search, 1, ['nToCheck' => 0, 'cItem' => new \Collection()]);

	}

	/** Chaque libellé « Numéro de compte » ouvre le champ de son propre formulaire, dans l'ordre des actions données. */
	private function checkFieldsAreNamed(string $h, array $actions, string $message): void {

		$found = [];

		foreach($this->query($h, '//label[normalize-space(.)="'.s("Numéro de compte").'"]') as $label) {
			$form = $this->query($h, '//form[.//input[@id="'.$label->getAttribute('for').'" and @data-autocomplete-url]]');
			$found[$label->getAttribute('for')] = basename(strtr(strtok($form->item(0)?->getAttribute('data-ajax-form') ?? '', '?'), ':', '/'));
		}

		$this->assertEquals($actions, array_values($found), 'le nom du compte ouvre son champ, '.$message);

	}

	private function query(string $h, string $path): \DOMNodeList {

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="utf-8"?>'.$h, LIBXML_NOERROR | LIBXML_NOWARNING);

		return new \DOMXPath($document)->query($path);

	}

}
?>
