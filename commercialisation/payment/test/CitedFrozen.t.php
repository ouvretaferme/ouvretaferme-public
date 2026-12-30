<?php
namespace payment;

/**
 * La reprise des règlements cités restés ouverts, `migration/2026-12-24-reglements-cites-figes.php` : chacun prend l'état
 * que le code pose aujourd'hui, et se juge ensuite par les gardes de l'écran (`Payment::acceptUpdate()`,
 * `Payment::acceptDelete()`). Un règlement que rien ne cite reste ouvert, comme un règlement plus récent que la reprise.
 *
 * Décor : des règlements de F1, créés dans la transaction du cas. La banque, le cahier et la comptabilité n'y sont que
 * cités, le script ne lit que le règlement.
 *
 * Lancement : dev/test package=payment file=CitedFrozen
 */
class CitedFrozenTest extends \dev\TransactionTest {

	private const LAST = '2026-05-26 23:59:59';
	private const FIRST = '2026-05-27 00:00:00';

	private \data\UpgradeLib $script;
	private Method $eMethod;

	protected function getTransactionModel(): \ModuleModel {
		return Payment::model();
	}

	public function setUp(): void {

		parent::setUp();

		$this->script = require LIME_DIRECTORY.'/migration/2026-12-24-reglements-cites-figes.php';
		$this->eMethod = MethodLib::getByFqn(new \structure\Structure(['id' => \structure\FixtureLib::F1]), MethodLib::TRANSFER);

	}

	public function testACitedPaymentIsFrozen(): void {

		$payments = [
			'banque' => $this->createPayment(['cashflow' => new \bank\Cashflow(['id' => 1])]),
			'cahier' => $this->createPayment(['cash' => new \cash\Cash(['id' => 1])]),
			'comptabilité' => $this->createPayment(['accountingHash' => 'zztestcite0000000001']),
			'rien' => $this->createPayment([]),
		];

		foreach($payments as $name => $ePayment) {
			$this->assertEquals([TRUE, TRUE], $this->getGuards($ePayment), 'témoin : cité par '.$name.', le règlement se modifie et se supprime avant la reprise');
		}

		$this->assertFalse($this->script->check(), 'la reprise reste à jouer');

		$this->script->run();

		$this->assertEquals([FALSE, TRUE], $this->getGuards($payments['banque']), 'rapproché, il ne se modifie plus et sa suppression défait encore le rapprochement');
		$this->assertEquals([FALSE, FALSE], $this->getGuards($payments['cahier']), 'au cahier de caisse, il ne se modifie ni ne se supprime');
		$this->assertEquals([FALSE, FALSE], $this->getGuards($payments['comptabilité']), 'en comptabilité, il ne se modifie ni ne se supprime');
		$this->assertEquals([TRUE, TRUE], $this->getGuards($payments['rien']), 'libre, il reste ouvert');

		$this->assertTrue($this->reload($payments['comptabilité'])['closedAt'] !== NULL, 'un règlement clos porte sa date');
		$this->assertTrue($this->script->check(), 'la reprise est jouée');

	}

	public function testTheScriptStopsAtItsDate(): void {

		$ePaymentLast = $this->createPayment(['accountingHash' => 'zztestcite0000000002'], self::LAST);
		$ePaymentFirst = $this->createPayment(['accountingHash' => 'zztestcite0000000003'], self::FIRST);

		$this->script->run();

		$this->assertTrue($this->reload($ePaymentLast)['closed'], 'le dernier de la période est repris');
		$this->assertFalse($this->reload($ePaymentFirst)['closed'], 'le premier d\'après ne l\'est pas');

	}

	private function createPayment(array $values, string $createdAt = self::LAST): Payment {

		$ePayment = new Payment($values + [
			'structure' => new \structure\Structure(['id' => \structure\FixtureLib::F1]),
			'source' => Payment::INVOICE,
			'method' => $this->eMethod,
			'methodName' => $this->eMethod['name'],
			'status' => Payment::PAID,
			'amountIncludingVat' => 10.55,
			'paidAt' => '2026-01-06',
			'createdAt' => $createdAt,
		]);

		// Par le modèle : l'état repris n'est plus celui que les Lib posent
		Payment::model()->insert($ePayment);

		return $ePayment;

	}

	/** @return bool[] [se modifie, se supprime] */
	private function getGuards(Payment $ePayment): array {

		$ePayment = $this->reload($ePayment);

		return [$ePayment->acceptUpdate(), $ePayment->acceptDelete()];

	}

	private function reload(Payment $ePayment): Payment {

		return Payment::model()
			->select(['id', 'status', 'updatable', 'locked', 'closed', 'closedAt', 'createdAt', 'externalId', 'onlineCheckoutId', 'onlineRefunded', 'method' => ['fqn']])
			->whereId($ePayment)
			->get();

	}

}
?>
