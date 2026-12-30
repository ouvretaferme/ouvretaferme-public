<?php
namespace payment;

/**
 * La suppression d'un règlement connecte la base de la structure avant son verrou : c'est la seule connexion où ses
 * migrations se jouent (data\MigrateLib::live()). Quelle que soit la source, la suppression relit et écrit dans cette
 * base : la facture électronique qu'elle recalcule, le rapprochement d'un règlement rapproché qu'elle défait.
 *
 * La migration elle-même ne s'éprouve pas ici : le test tourne dans une transaction, où live() ne joue rien. Ce qui
 * s'éprouve est la connexion avant le verrou, puisqu'elle a lieu même quand le verrou refuse la suppression.
 *
 * Lancement : dev/test package=payment file=DeleteConnection
 */
class DeleteConnectionTest extends \dev\TransactionTest {

	private const STRUCTURE = \structure\FixtureLib::F2;

	protected function getTransactionModel(): \ModuleModel {
		return Payment::model();
	}

	public function testDeleteConnectsStructureBeforeLock(): void {

		// Comme le rend la lecture du règlement : la structure déléguée ne porte que son id
		$eStructure = new \structure\Structure(['id' => self::STRUCTURE]);

		\structure\Structure::resetConnected();

		// Un règlement qu'aucune ligne ne porte : le verrou refuse, rien d'autre ne peut connecter la base
		$ePayment = new Payment([
			'id' => (int)Payment::model()->getValue(new \Sql('MAX(id)')) + 1,
			'source' => Payment::INVOICING,
			'structure' => $eStructure,
		]);

		$fw = new \FailWatch();

		PaymentLib::deleteUnderLock($ePayment);

		$this->assertTrue($fw->has('Payment::notDeletable'), 'le verrou refuse la suppression');
		$this->assertTrue(\structure\Structure::isConnected($eStructure), 'la base de la structure est connectée avant le verrou');

		// Hors transaction, live() lit la version de la structure connectée
		$this->assertTrue(\structure\Structure::getConnected()->offsetExists('version'), 'la structure connectée porte sa version');

	}

}
?>
