<?php
namespace amap;

/**
 * Les trois gardes qui retirent ou ajoutent une ligne de contrat se jugent derrière le verrou du
 * contrat, celui que la signature prend aussi (`SubscriptionLib::lockContracts()`) :
 *
 * 1. le refus d'homonyme d'un produit neuf (`ContractProductLib::createFromNewProduct()`), que deux
 *    onglets passaient ensemble pour créer deux produits du même nom ;
 * 2. les engagements relus par le retrait depuis la roue (`ContractProductLib::delete()`), où ceux
 *    que la page a lus avant une signature laissaient partir la formule signée ;
 * 3. les engagements de l'alignement de la marche (`ContractProductLib::synchronize()`).
 *
 * ⚠️ La transaction du cas a déjà figé sa vue : une seconde connexion qui signerait pendant l'attente
 * ne serait vue par aucune lecture nue, avant comme après le correctif. Le cas 2 rejoue donc la
 * lecture périmée de l'appelant, et les cas 1 et 3 fixent l'ordre des requêtes : la lecture qui garde
 * l'écriture vient après le verrou du contrat. Que ce verrou fasse attendre une seconde connexion,
 * c'est `dev\ReloadForUpdateTest` qui l'éprouve.
 *
 * Lancement : dev/test package=amap file=ContractProductLock
 */
class ContractProductLockTest extends SubscriptionFixtureTest {

	public function testANewProductNameIsComparedBehindTheContractLock(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[, $eContract] = $this->scene();

		$this->connect($this->userProducer);

		$input = [
			'id' => $eContract['id'],
			'name' => 'zzTest verrou '.uniqid(),
			'profile' => \product\Product::FOOD,
			'unit' => '',
			'privatePrice' => '4.2',
			'number' => '1'
		];

		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/contract:doCreateNewProduct', $input), 'témoin : le produit neuf n\'est pas créé');

		$result = NULL;

		$queries = \Database::capture(function() use(&$result, $input) {
			$result = $this->executePage('amap/contract:doCreateNewProduct', $input);
		});

		$this->assertEquals([\FailAction::class, 'ContractProduct::product.homonym'], $result, 'le second envoi crée un second produit du même nom');

		$product = \product\Product::model()->getTable();

		$this->assertOrdered(
			$queries,
			fn(string $query) => (str_contains($query, '`'.$product.'`') and str_contains($query, 'amapContractProduct') and str_contains($query, $input['name'])),
			'le nom du produit neuf'
		);

	}

	public function testDeleteRereadsTheEngagementsBehindTheContractLock(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->second($eContract);

		$eContractRead = $this->read($eContract);

		// La lecture de la page, avant la signature : `applyElement()` la pose pour la roue.
		ContractProductLib::fillEngaged($eContractRead);

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Camille'), $eProduct, $ePoint, $cDistribution);

		$this->assertEquals([], $eContractRead['productsEngaged'], 'témoin : la lecture de la page voit déjà la signature, le cas ne prouverait rien');

		$eContractProduct = ContractProduct::model()
			->select(['id', 'product' => ['name']])
			->whereContract($eContract)
			->whereProduct($eProduct)
			->get();

		$eContractProduct['contract'] = $eContractRead;

		$fw = new \FailWatch();
		$refused = FALSE;

		try {
			ContractProductLib::delete($eContractProduct);
		} catch(\FailAction) {
			$refused = TRUE;
		}

		$this->assertTrue($refused and $fw->has('ContractProduct::engaged'), 'la formule signée depuis la lecture de la page part du contrat');
		$this->assertTrue(ContractProduct::model()->whereId($eContractProduct['id'])->exists(), 'le refus a tout de même supprimé la ligne');

	}

	public function testSynchronizeReadsTheEngagementsBehindTheContractLock(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[, $eContract] = $this->scene();

		$this->second($eContract);

		$eContract = $this->read($eContract);

		$posted = ['product' => [], 'catalog' => [], 'number' => []];

		foreach(ContractProductLib::getByContract($eContract) as $eContractProduct) {
			$posted['product'][] = $eContractProduct['product']['id'];
			$posted['catalog'][] = $eContractProduct['catalog']->empty() ? '' : $eContractProduct['catalog']['id'];
			$posted['number'][] = (string)$eContractProduct['number'];
		}

		$fw = new \FailWatch();

		$queries = \Database::capture(fn() => ContractProductLib::synchronize($eContract, $posted));

		$this->assertTrue($fw->ok(), 'témoin : la liste inchangée est refusée : '.json_encode($fw->get()));

		$subscription = Subscription::model()->getTable();

		$this->assertOrdered(
			$queries,
			fn(string $query) => (str_starts_with(ltrim($query), 'SELECT') and str_contains($query, '`'.$subscription.'`')),
			'les engagements'
		);

	}

	/**
	 * La requête que `$guard` reconnaît vient après le verrou de la ligne du contrat, et ce verrou est
	 * la première lecture de la transaction du geste.
	 */
	private function assertOrdered(array $queries, \Closure $guard, string $what): void {

		$lock = $this->findLockOn($queries, Contract::model());
		$read = $this->findQuery($queries, $guard);

		$this->assertTrue($read !== NULL, 'la lecture qui garde l\'écriture ('.$what.') n\'est plus reconnue, le cas ne prouverait rien');
		$this->assertTrue($lock !== NULL, 'la lecture qui garde l\'écriture ('.$what.') ne prend pas le verrou du contrat');
		$this->assertTrue($lock !== NULL and $read !== NULL and $lock < $read, 'la lecture qui garde l\'écriture ('.$what.') se fait avant le verrou du contrat');

	}

	/** Une seconde formule : un contrat ouvert garde toujours une ligne, et le refus `empty` masquerait celui qu'on attend. */
	private function second(Contract $eContract): void {

		$eCatalog = \catalog\Catalog::model()
			->select('id')
			->whereStructure($this->structureFirst)
			->get();

		$eProduct = $this->product();

		$this->offer($eCatalog, $eProduct);
		$this->line($eContract, $eProduct, $eCatalog);

	}

	private function read(Contract $eContract): Contract {

		$select = Contract::getSelection();
		$select['producer'] = ['producer'];

		return Contract::model()
			->select($select)
			->whereId($eContract)
			->get();

	}

}
?>
