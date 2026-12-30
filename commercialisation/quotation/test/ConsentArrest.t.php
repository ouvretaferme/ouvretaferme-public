<?php
namespace quotation;

/**
 * Un arrêté de la mercuriale ne lit que les fermes qui ont consenti au partage de leurs données (défaut M6 de l'audit
 * du 2026-12-17), sauf pour le réseau qu'une ferme alimente : ses prix saisis y comptent sans ce consentement, et nulle
 * part ailleurs. Ses ventes et ses tarifs n'y entrent pas. `consentData` à NULL vaut refus (`Quotation.s.php`).
 *
 * Sept fermes témoins, une par combinaison de ce qu'elles accordent, entrent dans un seul arrêté :
 *
 * - `ReferenceLib::computeDay()`, sur une date ancienne où seuls les prix et les ventes semés par le test les font
 *   entrer, se relit dans `ReferenceDaily` et `Respondent` ;
 * - deux sources se lisent aussi au jour du test : les tarifs (`getCatalogues()`), qui n'ont pas d'historique, et les
 *   ventes (`getSales()`), qui passent par les produits rattachés.
 *
 * Décor : les structures du décor n'entrent dans aucun arrêté (`StructureLib::getInstalledSql()` les écarte), les
 * fermes témoins sont donc des structures fictives, posées dans la transaction avec leurs produits et leurs articles.
 * Rien ne s'écrit sur une ferme du décor, que les autres tests attendraient le temps de l'arrêté.
 *
 * ⚠️ Lent : l'arrêté relit les ventes de tout le parc, et le test en fait un seul.
 *
 * Lancement : dev/test package=quotation file=ConsentArrest
 */
class ConsentArrestTest extends \catalog\CatalogFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F1;

	/**
	 * Une date qui n'appartient à aucun arrêté : `computeDay()` efface la journée avant de l'écrire, et le prévisionnel
	 * ne parle que d'une date récente, ce qui épargne à l'arrêté d'ouvrir la base de chaque structure.
	 */
	const DATE = '2020-02-13';

	/** Au-delà de `RealStructureSentinel::FICTITIOUS_FROM`, et distinct des témoins de `CommunityDepartmentTest`. */
	const WITNESS = 999741;

	/** Le réseau dont les fermes témoins sont membres, puis celui dont aucune ne l'est. */
	const NETWORK = 999742;
	const NETWORK_OTHER = 999743;

	protected function getTransactionModel(): \ModuleModel {
		return new QuotationModel();
	}

	public function setUp(): void {

		parent::setUp();

		$this->forgetStructures();

	}

	public function tearDown(): void {

		parent::tearDown();

		// La ferme témoin et ses réseaux partent avec la transaction, pas les tableaux que l'arrêté garde pour le processus
		$this->forgetStructures();

		ReferenceLib::forgetCommunities();

	}

	/**
	 * Chaque ferme témoin a saisi le prix d'une cotation qu'elle vend, et vend une seconde cotation dont elle n'a saisi
	 * aucun prix.
	 */
	public function testArrestFollowsConsent(): void {

		if($this->requireQuotation() === FALSE) {
			return;
		}

		$eQuotation = $this->getQuotation();
		$eQuotationSold = $this->createQuotationBase('zzTest cotation vendue sans prix saisi', range(1, 12), Sector::VEGETABLE);

		$this->createNetwork(self::NETWORK);
		$this->createNetwork(self::NETWORK_OTHER);

		$network = [Reference::COMMUNITY.'|'.self::NETWORK, Reference::COMMUNITY_DEPARTMENT.'|'.QuotationSetting::getCommunityArea(self::NETWORK, '69')];
		$general = [Reference::COUNTRY.'|FR', Reference::DEPARTMENT.'|69', Reference::REGION.'|RHA'];
		$everywhere = array_merge($network, $general);
		sort($network);
		sort($general);
		sort($everywhere);

		// Ce que chaque ferme accorde, puis les zones où compte son prix saisi et celles où compte la cotation qu'elle vend
		$cases = [
			'consentement donné, alimente son réseau' => [TRUE, TRUE, \structure\Structure::REAL, $everywhere, $everywhere],
			'consentement donné, n\'alimente rien' => [TRUE, FALSE, \structure\Structure::REAL, $general, $general],
			'consentement refusé, alimente son réseau' => [FALSE, TRUE, \structure\Structure::REAL, $network, []],
			'consentement jamais donné, alimente son réseau' => [NULL, TRUE, \structure\Structure::REAL, $network, []],
			'consentement refusé, n\'alimente rien' => [FALSE, FALSE, \structure\Structure::REAL, [], []],
			'consentement jamais donné, n\'alimente rien' => [NULL, FALSE, \structure\Structure::REAL, [], []],
			'ferme de test, alimente son réseau' => [NULL, TRUE, \structure\Structure::TEST, [], []],
		];

		$farms = [];

		foreach($cases as $label => [$consent, $contributes, $producerType]) {

			$eStructure = $this->createWitness(self::WITNESS - count($farms), $consent, $producerType);

			$farms[$label] = $eStructure;

			$this->createAffiliation($eStructure, $contributes);

			SuggestionLib::create(new Suggestion([
				'structure' => $eStructure,
				'quotation' => $eQuotation,
				'type' => Suggestion::PRIVATE,
				'price' => 3.0,
				'startsAt' => self::DATE,
				'endsAt' => '2020-12-31',
			]));

			foreach([$eQuotation, $eQuotationSold] as $eQuotationAttached) {

				$eProduct = $this->createProductKg($eStructure, 'zzTest mercuriale consentement '.$eQuotationAttached['id']);

				ProductLib::create(new Product([
					'structure' => $eStructure,
					'product' => $eProduct,
					'quotation' => $eQuotationAttached,
					'status' => Product::ACCEPTED,
					'catalogPricePrivate' => 5.0,
					'catalogPricePro' => NULL,
				]));

				$this->createItemSold($eProduct, 4.0, self::DATE.' 08:00:00');
				$this->createItemSold($eProduct, 4.0, \Clock::now()->format('Y-m-d H:i:s'));

			}

		}

		ReferenceLib::computeDay(self::DATE);

		$catalogues = $this->call('getCatalogues');
		$sales = $this->call('getSales', [\Clock::date()]);

		foreach($cases as $label => [$consent, , , $areas, $areasSold]) {

			$eStructure = $farms[$label];
			$key = $eStructure['id'].'|'.$eQuotation['id'].'|'.Suggestion::PRIVATE;

			$this->assertEquals($areas, $this->getAreas(ReferenceDaily::model(), $eStructure, $eQuotation), $label.' : les zones où son prix saisi compte');
			$this->assertEquals($areasSold, $this->getAreas(ReferenceDaily::model(), $eStructure, $eQuotationSold), $label.' : les zones de la cotation qu\'elle vend sans en avoir saisi le prix');
			$this->assertEquals($areas, $this->getAreas(Respondent::model(), $eStructure), $label.' : les zones dont elle est répondante');

			$this->assertEquals($consent === TRUE, array_key_exists($key, $catalogues), $label.' : la lecture de son tarif');
			$this->assertEquals($consent === TRUE, array_key_exists($key, $sales), $label.' : la lecture de ses ventes par ses produits rattachés');

			if($areas === []) {
				continue;
			}

			$eReferenceDaily = ReferenceDaily::model()
				->select(['productPrice', 'itemPrice', 'forecastPrice', 'active'])
				->whereDate(self::DATE)
				->whereStructure($eStructure)
				->whereQuotation($eQuotation)
				->get();

			$this->assertEquals([3.0, ($consent === TRUE) ? 4.0 : NULL, NULL, $consent === TRUE], [
				$eReferenceDaily['productPrice'], $eReferenceDaily['itemPrice'], $eReferenceDaily['forecastPrice'], $eReferenceDaily['active']
			], $label.' : son prix saisi, son prix vendu, son prévisionnel et le poids que lui donnent ses ventes');

		}

	}

	/** Les zones d'une ferme dans une table de l'arrêté, `<niveau>|<zone>`. */
	private function getAreas(\ModuleModel $mModule, \structure\Structure $eStructure, Quotation $eQuotation = new Quotation()): array {

		$areas = [];

		$mModule
			->select(['level', 'area'])
			->whereDate(self::DATE)
			->whereStructure($eStructure)
			->where('quotation', $eQuotation, if: $eQuotation->notEmpty());

		foreach($mModule->getCollection() as ['level' => $level, 'area' => $area]) {
			$areas[] = $level.'|'.$area;
		}

		sort($areas);

		return $areas;

	}

	/** Écrit en direct : `AffiliationLib::create()` exige un utilisateur membre des deux structures, que l'arrêté ne lit pas. */
	private function createAffiliation(\structure\Structure $eStructure, bool $contributes): void {

		$eAffiliation = new \structure\Affiliation([
			'user' => new \user\User(['id' => self::NETWORK]),
			'structureProducer' => $eStructure,
			'structureCommunity' => new \structure\Structure(['id' => self::NETWORK]),
			'contributesQuotation' => $contributes,
		]);

		\structure\Affiliation::model()->insert($eAffiliation);

	}

	/** Écrit en direct, sans build() : l'arrêté ne lit du produit que son unité, et le reste de sa fiche ne le concerne pas. */
	private function createProductKg(\structure\Structure $eStructure, string $name): \product\Product {

		$eProduct = new \product\Product([
			'structure' => $eStructure,
			'name' => $name,
			'profile' => \product\Product::PLANT,
			'unit' => $this->getUnitKg(),
			'vat' => $this->getVat(),
			'organic' => \product\Product::NO,
			'qualities' => new \Set(),
		]);

		\product\Product::model()->insert($eProduct);

		return $eProduct;

	}

	/**
	 * Dix kilos vendus. Écrit en direct, sans ItemLib : une vente se crée dans la base de sa structure, que la ferme témoin
	 * n'a pas. L'arrêté ne lit de l'article que sa structure, son produit, son état, son montant, sa quantité et sa date.
	 */
	private function createItemSold(\product\Product $eProduct, float $price, string $soldAt): void {

		$eItem = new \selling\Item([
			'structure' => $eProduct['structure'],
			'sale' => new \selling\Sale(['id' => self::WITNESS]),
			'product' => $eProduct,
			'name' => $eProduct['name'],
			'profile' => \selling\Item::SALE,
			'type' => \selling\Item::PRIVATE,
			'status' => \selling\Sale::DELIVERED,
			'organic' => \product\Product::NO,
			'qualities' => new \Set(),
			'unitPrice' => $price,
			'number' => 10.0,
			'netPriceIncludingVat' => $price * 10,
			'netPriceExcludingVat' => $price * 10,
			'createdAt' => $soldAt,
			'deliveredAt' => substr($soldAt, 0, 10),
		]);

		\selling\Item::model()->insert($eItem);

	}

	/** Un réseau aux relevés allumés. Écrit en direct, `StructureLib::create()` validerait la transaction du test. */
	private function createNetwork(int $id): void {

		$eStructure = new \structure\Structure(['id' => $id]);

		$eCommunity = new \structure\Community(['structure' => $eStructure, 'fqn' => 'zztest-consentement-'.$id, 'quotationMinimum' => 5]);
		$eFeature = new \structure\Feature(['structure' => $eStructure, 'hasQuotation' => TRUE]);

		\structure\Community::model()->insert($eCommunity);
		\structure\Feature::model()->insert($eFeature);

		ReferenceLib::forgetCommunities();

	}

	private function call(string $method, array $arguments = []): mixed {
		return new \ReflectionMethod(ReferenceLib::class, $method)->invokeArgs(NULL, $arguments);
	}

	private function forgetStructures(): void {
		new \ReflectionProperty(ReferenceLib::class, 'cStructure')->setValue(NULL, []);
	}

	/**
	 * Une ferme installée, active, dans une zone cotée. Écrite en direct : `StructureLib::create()` crée sa base, ce
	 * qui validerait la transaction du test, et l'arrêté ne lit de la structure que son type, son consentement et son
	 * adresse.
	 */
	private function createWitness(int $id = self::WITNESS, ?bool $consent = TRUE, string $producerType = \structure\Structure::REAL): \structure\Structure {

		$eStructure = new \structure\Structure([
			'id' => $id,
			'name' => 'zzTest ferme témoin du consentement',
			'type' => \structure\Structure::PRODUCER,
			'producerType' => $producerType,
			'legalEmail' => 'zztest.consentement@example.org',
			'legalPostcode' => '69003',
			'legalCountry' => new \user\Country(['id' => \user\UserSetting::FR]),
			'consentData' => $consent,
			'status' => \structure\Structure::ACTIVE,
		]);

		\structure\Structure::model()->insert($eStructure);

		return $eStructure;

	}

}
?>
