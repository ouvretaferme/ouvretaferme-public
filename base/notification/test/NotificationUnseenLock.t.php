<?php
namespace notification;

/**
 * Le recalage du compteur de non vues compte sous le verrou des adhésions (`MemberLib::synchronizeNotificationsUnseen()`).
 *
 * Il pose une valeur absolue. Compté avant le verrou, il effaçait le cran qu'un traitement de la file ajoutait entre
 * le compte et l'écriture, et la cloche restait éteinte sur une notification non vue. Le traitement monte son cran
 * dans la transaction de ses lignes, donc ce cran attend le verrou que le recalage tient.
 *
 * Une seule connexion ne montre pas l'attente : le cas juge l'ordre des requêtes, le verrou de l'adhésion avant le
 * compte des notifications.
 *
 * Lancement : dev/test package=notification file=NotificationUnseenLock
 */
class NotificationUnseenLockTest extends NotificationFixtureTest {

	public function testReadCountsUnderMemberLock(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->emitSale(1030, 530);
		$this->emitSale(1031, 530);

		$eNotification = Notification::model()
			->select(['id'])
			->whereUser($this->eUserAdmin)
			->whereReference(1030)
			->get();

		$eNotification = NotificationLib::getByUser($this->eStructure, $this->eUserAdmin, $eNotification['id']);

		$queries = \Database::capture(fn() => NotificationLib::markRead($this->eStructure, $eNotification));

		$lock = $this->findLockOn($queries, \structure\Member::model());
		$count = $this->findQuery($queries, fn(string $query) => (
			str_contains($query, 'COUNT(*)') and
			str_contains($query, '`notification`')
		));

		$this->assertTrue($count !== NULL, 'témoin : la lecture recompte les non vues');
		$this->assertTrue($lock !== NULL, 'l\'adhésion se verrouille');
		$this->assertTrue($lock < $count, 'le verrou de l\'adhésion précède le compte');

		$this->assertEquals(1, $this->getUnseen($this->eUserAdmin), 'une lue, une non vue');

	}

}
?>
