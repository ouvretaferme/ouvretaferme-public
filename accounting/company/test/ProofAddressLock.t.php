<?php
namespace company;

/**
 * L'adresse de dépôt créée à la lecture (`ProofAddressLib::getCurrent()`), quand une autre connexion en crée une au
 * même moment :
 *
 * - deux structures sans adresse, voisines par leur numéro, créent chacune la leur sans s'attendre ;
 * - la création et l'avance de l'échéance verrouillent la ligne de la structure, où un second onglet attend son tour ;
 * - une adresse créée entre la première lecture et la relecture est reprise, sans en créer une seconde ;
 * - une transaction qui a déjà lu voit aussi une adresse créée ailleurs, quand sa propre vue l'ignore.
 *
 * Les structures sont neuves et partent avec la transaction du test. L'adresse que la seconde connexion valide n'en fait
 * pas partie, et `tearDown()` la retire.
 *
 * Lancement : dev/test package=company file=ProofAddressLock
 */
class ProofAddressLockTest extends \proof\ProofFixtureTest {

	/** « Lock wait timeout exceeded » de MySQL. */
	const LOCK_WAIT_TIMEOUT = 1205;

	/** La partie lisible des adresses validées par la seconde connexion, qui les reconnaît après un test tué. */
	const NAME = 'zztest-proof-address-lock';

	private \Database $database;

	/** Les adresses validées par la seconde connexion. */
	private array $committed = [];

	public function init(): void {

		parent::init();

		$this->database = new \Database('company');
		$this->database->exec('SET SESSION innodb_lock_wait_timeout = 1');

		// Ce qu'a laissé un test tué avant son tearDown(), reconnu à son âge : un autre lancement peut être en cours
		$this->committed = $this->database
			->query('SELECT id FROM '.$this->getTable().' WHERE name = '.$this->database->quote(self::NAME).' AND createdAt < NOW() - INTERVAL 1 HOUR')
			->fetchAll(\PDO::FETCH_COLUMN);

		$this->clean();

	}

	public function tearDown(): void {

		// La transaction du test tient encore les lignes qu'elle a verrouillées
		try {
			parent::tearDown();
		} finally {
			$this->clean();
		}

	}

	public function testTheNeighbourCreatesItsAddressAtTheSameTime(): void {

		$eStructure = $this->createStructure();

		$this->assertTrue(ProofAddressLib::getCurrent($eStructure)->notEmpty(), 'la structure sans adresse en reçoit une');
		$this->assertEquals(NULL, $this->createNeighbour($eStructure), 'et sa voisine crée la sienne sans l\'attendre');

		$this->assertNeighbourWaitsForALock($eStructure);

	}

	public function testExpiringDoesNotHoldTheNeighbour(): void {

		$eStructure = $this->createStructure();

		$this->assertEquals(0, ProofAddressLib::expire($eStructure, '2100-01-01 00:00:00'), 'une structure sans adresse n\'a rien à avancer');
		$this->assertEquals(NULL, $this->createNeighbour($eStructure), 'et sa voisine crée la sienne sans l\'attendre');

		$this->assertNeighbourWaitsForALock($eStructure);

	}

	public function testCreatingAnAddressHoldsTheStructure(): void {

		$eStructure = $this->createStructure();

		$queries = \Database::capture(fn() => ProofAddressLib::getCurrent($eStructure));

		$this->assertEquals(1, $this->countAddresses($eStructure), 'la structure sans adresse en reçoit une');
		$this->assertTrue($this->findLock($queries, $eStructure) !== NULL, 'la création verrouille la structure');

	}

	public function testExpiringHoldsTheStructure(): void {

		$eStructure = $this->createStructure();

		$queries = \Database::capture(fn() => ProofAddressLib::expire($eStructure, '2100-01-01 00:00:00'));

		$this->assertTrue($this->findLock($queries, $eStructure) !== NULL, 'l\'avance verrouille la structure');

	}

	/** L'adresse est créée sur la connexion du test, dès que `renew()` a ouvert sa transaction. */
	public function testAnAddressCreatedBeforeTheSecondReadIsTaken(): void {

		$eStructure = $this->createStructure();

		$eStructureRead = new class($eStructure->getArrayCopy()) extends \structure\Structure {

			public ?\Closure $onTransaction = NULL;

			public function offsetGet(mixed $key): mixed {

				if($this->onTransaction !== NULL and ProofAddress::model()->inCallerTransaction()) {
					$onTransaction = $this->onTransaction;
					$this->onTransaction = NULL;
					$onTransaction();
				}

				return parent::offsetGet($key);

			}

		};

		$eProofAddressBefore = new ProofAddress();

		$eStructureRead->onTransaction = function() use($eStructure, &$eProofAddressBefore): void {
			$eProofAddressBefore = ProofAddressLib::getCurrent($eStructure);
		};

		$eProofAddress = ProofAddressLib::getCurrent($eStructureRead);

		$this->assertTrue($eProofAddressBefore->notEmpty(), 'témoin : une adresse est créée entre la première lecture et la relecture');
		$this->assertTrue($eProofAddress->is($eProofAddressBefore), 'l\'adresse rendue est celle-là');
		$this->assertEquals(1, $this->countAddresses($eStructure), 'et il n\'en est pas créé une seconde');

	}

	public function testATransactionThatHasReadTakesTheAddressCreatedElsewhere(): void {

		$eStructure = $this->createStructure();

		ProofAddress::model()->beginTransaction();

			$proofAddressId = $this->createElsewhere($eStructure);

			$eProofAddress = ProofAddressLib::getCurrent($eStructure);

		ProofAddress::model()->commit();

		$this->assertEquals([$proofAddressId], $eProofAddress->empty() ? [] : [$eProofAddress['id']], 'l\'adresse du moment est celle créée ailleurs');
		$this->assertEquals(0, $this->countAddresses($eStructure), 'et la transaction n\'en crée pas une seconde');

	}

	public function testATransactionThatHasReadExpiresTheAddressCreatedElsewhere(): void {

		$eStructure = $this->createStructure();

		ProofAddress::model()->beginTransaction();

			$this->createElsewhere($eStructure);

			$expired = ProofAddressLib::expire($eStructure, '2100-01-01 00:00:00');

		ProofAddress::model()->commit();

		$this->assertEquals(1, $expired, 'l\'adresse créée ailleurs est avancée');

	}

	/** Une structure qui tient une comptabilité et n'a jamais eu d'adresse. */
	private function createStructure(): \structure\Structure {

		$eStructure = new \structure\Structure([
			'name' => 'Décor ProofAddressLock',
			'legalEmail' => 'decor.adresse@example.org',
			'type' => \structure\Structure::PRODUCER,
			'producerType' => \structure\Structure::REAL,
			'status' => \structure\Structure::ACTIVE,
		]);

		\structure\Structure::model()->insert($eStructure);

		$eFeature = new \structure\Feature([
			'structure' => $eStructure,
			'hasAccounting' => TRUE,
		]);

		\structure\Feature::model()->insert($eFeature);

		return $eStructure;

	}

	/** L'adresse de la structure suivante, créée puis annulée par la seconde connexion : NULL, ou 1205 si elle a attendu. */
	private function createNeighbour(\structure\Structure $eStructure): ?int {

		$this->database->beginTransaction();

		try {
			return $this->getWait(fn() => $this->insert($eStructure['id'] + 1));
		} finally {
			$this->database->rollBack();
		}

	}

	private function getWait(\Closure $query): ?int {

		try {

			$query();

			return NULL;

		} catch(\Exception $e) {

			if(str_contains($e->getMessage(), 'Lock wait timeout exceeded') === FALSE) {
				throw $e;
			}

			return self::LOCK_WAIT_TIMEOUT;

		}

	}

	/** Le témoin : les deux structures se suivent dans l'index, une lecture qui verrouille retient bien la voisine. */
	private function assertNeighbourWaitsForALock(\structure\Structure $eStructure): void {

		ProofAddress::model()
			->select('id')
			->whereStructure($eStructure)
			->option('for-update')
			->getCollection();

		$this->assertEquals(self::LOCK_WAIT_TIMEOUT, $this->createNeighbour($eStructure), 'témoin : une lecture qui verrouille la ferait attendre');

	}

	/** L'adresse de la structure validée par la seconde connexion, après une lecture qui a figé la vue de la transaction. */
	private function createElsewhere(\structure\Structure $eStructure): int {

		$this->assertEquals(0, $this->countAddresses($eStructure), 'la structure n\'a pas d\'adresse');

		$proofAddressId = $this->insert($eStructure['id']);
		$this->committed[] = $proofAddressId;

		$this->assertEquals(0, $this->countAddresses($eStructure), 'témoin : la vue de la transaction ignore l\'adresse créée ailleurs');

		return $proofAddressId;

	}

	// Hors du Lib, qui écrirait sur la connexion du test
	private function insert(int $structureId): int {

		$this->database->exec('INSERT INTO '.$this->getTable().' (`structure`, `name`, `code`, `expiresAt`, `createdAt`) VALUES ('.$structureId.', '.$this->database->quote(self::NAME).', '.$this->database->quote(bin2hex(random_bytes(4))).', '.$this->database->quote(date('Y-m-d H:i:s', \Clock::shift('+1 year'))).', NOW())');

		return (int)$this->database->lastInsertId();

	}

	/** Les adresses de la structure dans la vue de la transaction. */
	private function countAddresses(\structure\Structure $eStructure): int {
		return ProofAddress::model()->whereStructure($eStructure)->count();
	}

	private function clean(): void {

		if($this->committed !== []) {
			$this->database->exec('DELETE FROM '.$this->getTable().' WHERE id IN ('.implode(', ', array_map(intval(...), $this->committed)).')');
		}

		$this->committed = [];

	}

	private function getTable(): string {

		$mProofAddress = ProofAddress::model();

		return '`'.$mProofAddress->getDatabase().'`.`'.$mProofAddress->getTable().'`';

	}

}
?>
