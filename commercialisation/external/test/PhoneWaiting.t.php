<?php
namespace external;

// L'exécuteur ne charge que le fichier du test demandé
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * La liste des ventes à importer au téléphone : ce que la carte d'un document montre, avec son client ou sans, à côté de ce
 * que le tableau du bureau garde.
 *
 * Un cas ne lit que ce que la largeur montre (`PhoneFixture`), et seulement les rangs de ses documents. Le rendu à 360 px,
 * la carte qui s'ouvre au toucher comprise, se juge dans Chrome.
 *
 * Lancement : dev/test package=external file=PhoneWaiting
 */
class PhoneWaitingTest extends ImportFixtureTest {

	use \main\PhoneFixture;

	const int PHONE = 360;

	const int DESKTOP = 1199;

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

	}

	/**
	 * Un document lu qui a son client et son montant : la carte dit l'un et l'autre, le document, son état et ce qui reste à
	 * faire. Elle ne dit ni la date de son dépôt ni « Client » devant le nom.
	 */
	public function testACardOpensOnItsCustomer(): void {

		$eDocumentReady = $this->createDocument();
		$eDocumentPending = $this->createDocument(header: ['rapport' => '20261003002'] + self::HEADER, settled: FALSE);

		$name = $this->getCustomer()->getName();

		$this->assertEquals(
			[$name, 'Ticket de balance du 03/10/2026', '1 581,00 €', 'À importer'],
			$this->getCells($eDocumentReady, self::PHONE),
			'un ticket dont l\'import n\'attend que son bouton'
		);

		$this->assertEquals(
			[$name, 'Ticket de balance du 03/10/2026', '1 581,00 €', 'À paramétrer', '28 lignes à associer'],
			$this->getCells($eDocumentPending, self::PHONE),
			'un ticket qui attend ses lignes dit ce qui reste à faire'
		);

	}

	/**
	 * Sans client à montrer, la carte s'ouvre sur le nom du document et garde la date de son dépôt : un ticket lu dont le
	 * client n'est pas choisi, et un document que la lecture n'a pas fini de lire, même déposé avec un client.
	 */
	public function testACardWithoutCustomerOpensOnItsDocument(): void {

		$eDocumentRead = $this->createDocument();
		$eDocumentRead['customer'] = new \selling\Customer();
		DocumentLib::update($eDocumentRead, ['customer']);

		$eDocumentReading = new Document(['customer' => $this->getCustomer()]);
		DocumentLib::create($eDocumentReading, new \Collection([FileLib::build(base64_decode(self::PNG), 0)]));

		$this->assertEquals(
			['Ticket de balance du 03/10/2026', '05/10/2026 à 10:00', '1 581,00 €', 'À paramétrer', 'Choisissez d\'abord le client'],
			$this->getCells($eDocumentRead, self::PHONE),
			'un ticket sans client'
		);

		$this->assertEquals(
			['Document déposé', '05/10/2026 à 10:00', 'En lecture', 'En attente de lecture'],
			$this->getCells($eDocumentReading, self::PHONE),
			'un document en cours de lecture'
		);

	}

	/**
	 * Deux commandes d'un même client et du même jour, sans montant, ne se distinguent dans la liste que par leur dépôt : la
	 * carte le dit, à l'heure près, à la place du montant. Au bureau, où le dépôt a sa colonne, celle du montant reste vide.
	 */
	public function testTwoOrdersOfACustomerStayApart(): void {

		$eDocumentMorning = $this->createOrderWithoutAmount('CDE-1');

		$this->setClock('2026-10-05 16:30:00');

		$eDocumentAfternoon = $this->createOrderWithoutAmount('CDE-2');

		$name = $this->getCustomer()->getName();

		$this->assertEquals(
			[$name, 'Commande du 03/10/2026', '05/10 à 10:00', 'À importer'],
			$this->getCells($eDocumentMorning, self::PHONE),
			'la commande déposée le matin'
		);

		$this->assertEquals(
			[$name, 'Commande du 03/10/2026', '05/10 à 16:30', 'À importer'],
			$this->getCells($eDocumentAfternoon, self::PHONE),
			'la commande déposée l\'après-midi'
		);

		$this->assertEquals('', $this->getCells($eDocumentMorning, self::DESKTOP)[3], 'au bureau, la colonne du montant montre la date du dépôt');

	}

	/**
	 * Un document attend jusqu'à un an, donc passe le 1er janvier : le dépôt d'une commande dit son année dès qu'elle n'est plus
	 * celle en cours, sans quoi un dépôt de décembre se lirait en janvier comme une date à venir.
	 */
	public function testADepositOfAnotherYearShowsItsYear(): void {

		$this->setClock('2026-12-30 10:00:00');

		$eDocument = $this->createOrderWithoutAmount('CDE-1');

		$this->setClock('2026-12-31 23:59:59');
		$this->assertEquals('30/12 à 10:00', $this->getCells($eDocument, self::PHONE)[2], 'le dernier jour de l\'année du dépôt');

		$this->setClock('2027-01-01 00:00:00');
		$this->assertEquals('30/12/2026 à 10:00', $this->getCells($eDocument, self::PHONE)[2], 'le premier jour de l\'année suivante');

	}

	/**
	 * Une vente de 0 € a un montant : il se lit à chaque largeur, et la date du dépôt ne prend pas sa place au téléphone.
	 */
	public function testAZeroAmountIsAnAmount(): void {

		$eDocument = $this->createDocument();

		// Sans build() : la lecture seule pose un montant, aucun formulaire ne le demande
		$eDocument['amountIncludingVat'] = 0.0;
		DocumentLib::update($eDocument, ['amountIncludingVat']);

		$name = $this->getCustomer()->getName();

		$this->assertEquals([$name, 'Ticket de balance du 03/10/2026', '0,00 €'], array_slice($this->getCells($eDocument, self::PHONE), 0, 3), 'au téléphone');
		$this->assertEquals(['05/10/2026 à 10:00', 'Ticket de balance du 03/10/2026', $name, '0,00 €'], array_slice($this->getCells($eDocument, self::DESKTOP), 0, 4), 'au bureau');

	}

	/**
	 * Le tableau du bureau garde ses valeurs sous leurs colonnes, chacune une fois : une valeur absente y laisse sa cellule
	 * vide, et un rang a autant de cellules que la tête.
	 */
	public function testTheTableKeepsItsColumns(): void {

		$eDocument = $this->createDocument();

		$eDocumentWithout = $this->createDocument(header: ['rapport' => '20261003002'] + self::HEADER);
		$eDocumentWithout['customer'] = new \selling\Customer();
		DocumentLib::update($eDocumentWithout, ['customer']);

		$this->assertEquals(
			['05/10/2026 à 10:00', 'Ticket de balance du 03/10/2026', $this->getCustomer()->getName(), '1 581,00 €', 'À importer', '', ''],
			$this->getCells($eDocument, self::DESKTOP),
			'un ticket qui a son client'
		);

		$this->assertEquals(
			['05/10/2026 à 10:00', 'Ticket de balance du 03/10/2026', '', '1 581,00 €', 'À paramétrer', 'Choisissez d\'abord le client', ''],
			$this->getCells($eDocumentWithout, self::DESKTOP),
			'un ticket sans client'
		);

		$this->assertEquals(7, $this->getList(self::DESKTOP)->querySelectorAll('.util-table-head > div')->length, 'la tête n\'a pas autant de colonnes que les rangs');

	}

	/**
	 * Chaque rang mène à la fiche de son document, à chaque largeur, et l'abandon du bureau vise ce document : il n'est pas
	 * proposé au téléphone, où la fiche le porte. Un document sans client n'a, au téléphone, que le lien de son chevron.
	 */
	public function testEachRowOpensItsDocument(): void {

		$eDocumentWithout = $this->createDocument(header: ['rapport' => '20261003003'] + self::HEADER);
		$eDocumentWithout['customer'] = new \selling\Customer();
		DocumentLib::update($eDocumentWithout, ['customer']);

		$cDocument = new \Collection([
			$this->createDocument(),
			$this->createDocument(header: ['rapport' => '20261003002'] + self::HEADER),
			$eDocumentWithout
		]);

		foreach($cDocument as $eDocument) {

			$url = '/'.$this->eStructure['id'].'/vente-externe/'.$eDocument['id'];

			foreach([self::PHONE, self::DESKTOP] as $width) {

				$links = $this->getRow($eDocument, $width)->querySelectorAll('a[href]');

				$this->assertTrue($links->length > 0, 'à '.$width.' px, le rang n\'ouvre rien');

				foreach($links as $link) {
					$this->assertEquals($url, $link->getAttribute('href'), 'à '.$width.' px, le rang ouvre la fiche d\'un autre document');
				}

			}

			$abandons = fn(int $width): array => array_map(
				fn(\Dom\Element $link) => (int)$link->getAttribute('post-id'),
				iterator_to_array($this->getRow($eDocument, $width)->querySelectorAll('a[data-ajax]'), FALSE)
			);

			$this->assertEquals([$eDocument['id']], $abandons(self::DESKTOP), 'la corbeille n\'abandonne pas le document de son rang');
			$this->assertEquals([], $abandons(self::PHONE), 'la carte propose l\'abandon');

		}

	}

	/**
	 * Le nom du client, que la carte et le tableau écrivent chacun, s'y lit tel qu'il a été saisi.
	 */
	public function testTheNameOfTheCustomerIsEscaped(): void {

		$name = 'Épicerie <b>du marché</b> & fils';

		$eCustomer = $this->getCustomer();
		$eCustomer->merge(['name' => $name, 'commercialName' => $name]);
		\selling\CustomerLib::update($eCustomer, ['name', 'commercialName']);

		$eDocument = $this->createDocument();

		$this->assertEquals($name, $this->getCells($eDocument, self::PHONE)[0], 'au téléphone');
		$this->assertEquals($name, $this->getCells($eDocument, self::DESKTOP)[2], 'au bureau');

	}

	/** Une commande, que la lecture laisse toujours sans montant : celui du ticket que la fabrique fait lire lui est retiré. */
	private function createOrderWithoutAmount(string $number): Document {

		$eDocument = $this->createTyped(Document::ORDER, $number, '2026-10-02');

		// Sans build() : la lecture seule pose un montant, aucun formulaire ne le demande
		$eDocument['amountIncludingVat'] = NULL;
		DocumentLib::update($eDocument, ['amountIncludingVat']);

		return $eDocument;

	}

	/** La liste que la page rend, réduite à ce que la largeur montre. */
	private function getList(int $width): \Dom\HTMLDocument {

		$html = new DocumentUi()->getWaitingTable(DocumentLib::getWaiting($this->eStructure));

		return match($width) {
			self::PHONE => $this->getPhoneDocument($html),
			self::DESKTOP => $this->getDesktopDocument($html),
		};

	}

	private function getRow(Document $eDocument, int $width): \Dom\Element {

		$row = $this->getList($width)->getElementById('external-waiting-'.$eDocument['id']);

		if($row === NULL) {
			throw new \Exception('Document '.$eDocument['id'].' is missing from the list');
		}

		return $row;

	}

	/**
	 * Les textes des cellules que la largeur montre, dans l'ordre du balisage. Une cellule vide garde sa colonne au bureau et
	 * ne s'affiche pas au téléphone.
	 */
	private function getCells(Document $eDocument, int $width): array {

		$texts = array_map($this->getPhoneText(...), iterator_to_array($this->getRow($eDocument, $width)->children, FALSE));

		return match($width) {
			self::PHONE => array_values(array_filter($texts, fn(string $text) => $text !== '')),
			self::DESKTOP => $texts,
		};

	}

}
?>
