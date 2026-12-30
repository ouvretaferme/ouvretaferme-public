<?php
namespace series;

/**
 * L'état d'une intervention : un état absent est refusé sur son champ, sans erreur PHP, à la création comme à la
 * modification.
 *
 * Lancement : dev/test package=series file=TaskStatusMissing
 */
class TaskStatusMissingTest extends \Test {

	private function isRefused(array $e, array $input): bool {

		$fw = new \FailWatch();
		new Task($e)->build(['status'], $input);

		return $fw->has('Task::status.check');

	}

	public function testStatus(): void {

		$this->assertTrue($this->isRefused(['status' => NULL], []), 'à la création, un état absent est refusé');
		$this->assertFalse($this->isRefused(['status' => NULL], ['status' => Task::TODO]), 'un état posté est accepté');
		$this->assertTrue($this->isRefused(['id' => 1, 'status' => Task::DONE], []), 'à la modification, un état absent est refusé');

	}

}
?>
