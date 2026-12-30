<?php
namespace amap;

require_once __DIR__.'/SaleOpeningFixture.t.php';

/**
 * Les deux passes des ventes, quand les bases de deux structures productrices ne s'ouvrent pas
 * (`SaleLib::openInPass()`) :
 *
 * 1. la création passe à la structure suivante, journalise chacune une seule fois pour ses deux dates, n'annonce ni aux
 *    producteurs ni à l'AMAP la fin des commandes de ventes qui n'existent pas, et le passage qui suit sert et annonce ;
 * 2. la livraison passe à la structure suivante, les journalise, laisse leurs ventes confirmées, et les livre au
 *    passage qui suit.
 *
 * L'ouverture échoue sur une version sous le plancher des migrations, que `MigrateLib` refuse sans rien écrire. Elle ne
 * migre et ne s'isole que hors de toute transaction : la passe en échec se joue par `outsideTestTransaction()` sur un
 * décor à elle, validé, où elle n'écrit rien. Le passage qui suit se joue dans la transaction de la méthode, qui défait
 * ses ventes.
 *
 * Une erreur sur une vente, la base ouverte, est éprouvée par `SaleError`. Décor : `SaleOpeningFixtureTest`.
 *
 * Lancement : dev/test package=amap file=SaleOpening
 */
class SaleOpeningTest extends SaleOpeningFixtureTest {

	public function testAProducerWhoseBaseDoesNotOpenIsServedByTheNextCreation(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$cDistribution = $this->datesToServe();
		$eDistributionFirst = $this->nth($cDistribution, 0);
		$eDistributionSecond = $this->nth($cDistribution, 1);

		$this->setClock($this->shift($eDistributionFirst, -1).' 01:00:00');

		$warnings = $this->failing(fn() => $this->create($cDistribution));

		$this->assertWarnings($warnings, 'amap/cron/sale:create');

		foreach([$eDistributionFirst, $eDistributionSecond] as $eDistribution) {
			$this->assertEquals(0, $this->salesOf($eDistribution)->count(), 'une vente est née sans que la base s\'ouvre');
			$this->assertEquals(0, $this->countProducersAnnounced($eDistribution), 'un producteur apprend la fin des commandes de ventes qui ne sont pas nées');
		}

		$this->assertFalse($this->isAmapAnnounced($eDistributionFirst), 'l\'AMAP reçoit le récapitulatif de la veille sans les ventes des bases qui ne s\'ouvrent pas');

		$this->assertEquals([], $this->warningsOf(fn() => $this->create($cDistribution)), 'le passage qui suit l\'échec se journalise encore');

		foreach([$eDistributionFirst, $eDistributionSecond] as $eDistribution) {
			$this->assertEquals(2, $this->salesOf($eDistribution)->count(), 'la date n\'est pas servie par ses deux producteurs au passage qui suit l\'échec');
			$this->assertEquals(2, $this->countProducersAnnounced($eDistribution), 'témoin : la fin des commandes ne s\'annonce pas aux producteurs à cette heure, l\'absence d\'annonce pendant l\'échec ne prouverait rien');
		}

		$this->assertTrue($this->isAmapAnnounced($eDistributionFirst), 'l\'AMAP ne reçoit pas le récapitulatif au passage qui suit l\'échec');

	}

	public function testAProducerWhoseBaseDoesNotOpenIsDeliveredByTheNextRun(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistributionOpening, 0);

		$this->assertEquals([\selling\Sale::CONFIRMED, \selling\Sale::CONFIRMED], $this->statusesOf($eDistribution), 'témoin : les ventes du décor n\'attendent pas leur livraison, le cas ne prouverait rien');

		$this->setClock($this->shift($eDistribution, 1).' 01:30:00');

		$warnings = $this->failing(fn() => $this->deliver());

		$this->assertWarnings($warnings, 'amap/cron/sale:deliver');
		$this->assertEquals([\selling\Sale::CONFIRMED, \selling\Sale::CONFIRMED], $this->statusesOf($eDistribution), 'une vente passe livrée sans que la base s\'ouvre');

		$this->assertEquals([], $this->warningsOf(fn() => $this->deliver()), 'le passage qui suit l\'échec se journalise encore');
		$this->assertEquals([\selling\Sale::DELIVERED, \selling\Sale::DELIVERED], $this->statusesOf($eDistribution), 'une vente n\'est pas livrée au passage qui suit l\'échec');

	}

	/** Une ligne par structure du décor, au nom de la passe et de la structure. */
	private function assertWarnings(array $warnings, string $pass): void {

		$this->assertEquals(2, count($warnings), 'le journal ne porte pas une ligne par structure dont la base ne s\'ouvre pas : '.json_encode($warnings));

		foreach($this->structures() as $eStructure) {

			$prefix = $pass.': structure '.$eStructure['id'].': ';

			$this->assertEquals(1, count(array_filter($warnings, fn(string $warning) => str_starts_with($warning, $prefix))), 'le journal ne nomme pas la passe et la structure #'.$eStructure['id'].' : '.json_encode($warnings));

		}

	}

	/** La passe jouée comme la tâche, sur une base qui ne s'ouvre pas : ce qu'elle journalise, une exception qui en sort étant un échec. */
	private function failing(\Closure $pass): array {

		$thrown = NULL;

		$warnings = $this->warningsOf(function() use($pass, &$thrown) {
			$thrown = $this->outsideTestTransaction(fn() => $this->belowFloor(fn() => $this->throws($pass)));
		});

		$this->assertEquals(NULL, $thrown, 'une base qui ne s\'ouvre pas arrête la passe');

		return $warnings;

	}

	private function belowFloor(\Closure $pass): mixed {

		$cStructure = $this->structures()->makeCollection(fn(\structure\Structure $eStructure) => \structure\Structure::model()
			->select(['id', 'version'])
			->whereId($eStructure)
			->get());

		try {

			foreach($cStructure as $eStructure) {
				$this->writeVersion($eStructure, (\data\MigrateLib::FLOOR - 1) * 10);
			}

			return $pass();

		} finally {

			foreach($cStructure as $eStructure) {
				$this->writeVersion($eStructure, $eStructure['version']);
			}

		}

	}

	private function writeVersion(\structure\Structure $eStructure, int $version): void {

		\structure\Structure::model()
			->whereId($eStructure)
			->update(['version' => $version]);

	}

}
?>
