<?php
namespace structure;

/**
 * Une écriture qui lève referme la transaction qu'elle a ouverte. Une passe de nuit attrape l'exception d'un élément et
 * continue : laissée ouverte, la transaction emporterait les écritures de tous les éléments suivants à la fin du passage.
 *
 * Aucune ligne n'est écrite : le compteur lève avant d'écrire. La méthode ne tourne pas sous une transaction du test,
 * sans quoi il n'y aurait rien à refermer. La seconde lecture d'une aide est éprouvée par `aid\WatchChangeAbandonedTest`.
 *
 * Lancement : dev/test package=structure file=TransactionAbandoned
 */
class TransactionAbandonedTest extends \Test {

	public function testUnseenCounter(): void {

		$this->assertAbandoned(Member::model(), 'le compteur des notifications', fn() => MemberLib::synchronizeNotificationsUnseen(
			new Structure(['id' => FixtureLib::F1]),
			[0],
			fn() => throw new \RuntimeException('panne du témoin')
		));

	}

	private function assertAbandoned(\ModuleModel $model, string $label, \Closure $closure): void {

		$this->assertFalse($model->inTransaction(), $label.' : aucune transaction au départ');

		$thrown = NULL;

		try {
			$closure();
		} catch(\Throwable $exception) {
			$thrown = $exception;
		}

		$this->assertTrue($thrown !== NULL, $label.' : l\'exception remonte à l\'appelant');
		$this->assertFalse($model->inTransaction(), $label.' : la transaction est refermée');

		if($model->inTransaction()) {
			\ModuleModel::rollBackEverything();
		}

	}

}
?>
