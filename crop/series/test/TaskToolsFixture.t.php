<?php
namespace series;

/**
 * Le décor des tests qui lisent le nombre et le retrait du matériel d'une intervention : du matériel de chaque sorte, et
 * les trois colonnes (`tools`, `toolsQuantity`, `toolsRemoved`) posées puis relues en base.
 */
abstract class TaskToolsFixtureTest extends SeriesFixtureTest {

	/**
	 * Du matériel qu'aucune action ne se réserve : un arceau, un plateau (`tray`) ou un produit (`phyto`).
	 */
	protected function createTool(?string $routineName = NULL): \work\Tool {

		$this->stopOnClosedTransaction('avant createTool()');

		$eTool = new \work\Tool([
			'name' => 'Matériel '.uniqid(),
			'structure' => $this->eStructure,
			'action' => new \work\Action(),
			'stock' => NULL,
			'comment' => NULL,
			'routineName' => $routineName,
			'routineValue' => match($routineName) {
				NULL => NULL,
				'tray' => ['value' => 77, 'length' => 60, 'width' => 40],
				'phyto' => ['amm' => NULL, 'dose' => 1.0, 'unit' => 'kg/ha', 'water' => NULL, 'functions' => NULL, 'formulation' => NULL, 'organic' => FALSE, 'readyToUse' => FALSE],
			},
		]);

		// Sans build(), qui exigerait l'action de la routine : ici, seule la sorte de matériel compte
		\work\ToolLib::create($eTool);

		$this->forgetTools();

		return $eTool;

	}

	/**
	 * Le matériel de la structure est gardé en cache pour le processus (`\work\ToolLib::deferred()`), que la transaction
	 * annulée du cas précédent ne vide pas.
	 */
	protected function forgetTools(): void {
		new \ReflectionProperty(\work\ToolCrud::class, 'cache')->setValue(NULL, []);
	}

	/** Fait de ces interventions les occurrences d'une répétition, par le modèle : `createFromTask()` créerait d'elle-même les suivantes. */
	protected function setRepeat(Task ...$tasks): void {

		$eRepeat = new Repeat($tasks[0]->extracts(RepeatLib::getTaskProperties()) + [
			'season' => $this->getSeason(),
			'variety' => new \plant\Variety(),
			'methods' => [],
			'products' => [],
			'description' => NULL,
			'timeExpected' => NULL,
			'harvestSize' => new \plant\Size(),
			'fertilizer' => NULL,
			'frequency' => Repeat::W1,
			'start' => week_date_starts($tasks[0]['plannedWeek']),
			'current' => week_date_starts(array_last($tasks)['plannedWeek']),
			'stop' => array_last($tasks)['plannedWeek'],
			'completed' => TRUE,
		]);

		Repeat::model()->insert($eRepeat);
		Task::model()->whereId('IN', array_map(fn(Task $eTask) => $eTask['id'], $tasks))->update(['repeat' => $eRepeat]);

	}

	/**
	 * `$laid` et `$removed` se donnent `[id => nombre]`, NULL sans nombre.
	 */
	protected function setUses(Task|\sequence\Flow $e, array $laid, array $removed = []): void {

		$quantities = array_filter($laid + $removed, fn(?int $quantity) => $quantity !== NULL);

		$e['tools'] = array_keys($laid + $removed);
		$e['toolsQuantity'] = ($quantities === []) ? NULL : $quantities;
		$e['toolsRemoved'] = ($removed === []) ? NULL : array_keys($removed);

		$properties = ['tools', 'toolsQuantity', 'toolsRemoved'];

		// Sans build() : le décor pose ce que l'intervention porte déjà quand le geste éprouvé commence
		if($e instanceof Task) {
			TaskLib::update($e, $properties);
		} else {
			\sequence\FlowLib::update($e, $properties);
		}

	}

	/**
	 * Ce que porte la base, `[matériel, nombres, matériel retiré]`, par identifiant croissant : l'ordre du matériel d'une
	 * intervention ne dit rien.
	 */
	protected function readUses(Task|Repeat|\sequence\Flow $e): array {

		$mElement = match($e::class) {
			Task::class => Task::model(),
			Repeat::class => Repeat::model(),
			\sequence\Flow::class => \sequence\Flow::model(),
		};

		$eElementSaved = $mElement
			->select(['tools', 'toolsQuantity', 'toolsRemoved'])
			->whereId($e)
			->get();

		$tools = $eElementSaved['tools'];
		$toolsQuantity = $eElementSaved['toolsQuantity'];
		$toolsRemoved = $eElementSaved['toolsRemoved'];

		sort($tools);

		if($toolsQuantity !== NULL) {
			ksort($toolsQuantity);
		}

		if($toolsRemoved !== NULL) {
			sort($toolsRemoved);
		}

		return [$tools, $toolsQuantity, $toolsRemoved];

	}

}
?>
