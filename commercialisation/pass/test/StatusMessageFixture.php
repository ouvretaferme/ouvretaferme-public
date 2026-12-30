<?php
namespace pass;

/**
 * Ce que la réponse d'un changement d'état sur des livraisons (`delivery:doUpdateDeliveredCollection` et ses voisines) dit à l'écran. Le décor d'une transaction
 * (`DeliveryDoneDates`) et celui de deux personnes à la fois (`DeliveryStatusSimultaneous`) ne partagent aucune classe.
 */
trait StatusMessageFixture {

	/**
	 * Les messages de succès que la vue rend, avec leurs liens.
	 *
	 * @return string[]
	 */
	protected function readStatusMessages(\ViewAction $action, string $route): array {
		return array_map(fn(array $arguments) => $arguments[0], $this->readStatusInstructions($action, $route, 'success'));
	}

	/**
	 * Les refus que la vue rend, dans le bandeau d'erreur.
	 *
	 * @return string[]
	 */
	protected function readStatusRefusals(\ViewAction $action, string $route): array {
		return array_merge(...array_map(fn(array $arguments) => array_column($arguments[0], 1), $this->readStatusInstructions($action, $route, 'errors')));
	}

	/** @return list<array> Les arguments de chaque instruction `$name` de la réponse */
	private function readStatusInstructions(\ViewAction $action, string $route, string $name): array {

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);
		$output = new \ReflectionMethod(\View::class, 'getOutput')->invoke($this->getView('pass/delivery', $route), $data, NULL);

		$found = [];

		// Sans message, la réponse n'a que le rechargement de la liste
		foreach($output['__instructions'] ?? [] as $instruction) {

			if($instruction[0] !== 'js') {
				continue;
			}

			foreach($instruction[1] as [$js, $arguments]) {
				if($js === $name) {
					$found[] = $arguments;
				}
			}

		}

		return $found;

	}

	/** Le message tel qu'il se lit, sans ses liens. */
	protected static function getMessageText(string $message): string {
		return str_replace(["\u{A0}", "\u{202F}"], ' ', html_entity_decode(strip_tags($message)));
	}

}
?>
