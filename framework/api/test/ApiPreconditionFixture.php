<?php
namespace apiPreconditionFixture;

/**
 * L'observateur que `ApiPreconditionTest` inscrit à la documentation : il déclare la raison de la 412 de
 * DELETE plant/{id}, refusée par le socle sur `Plant::acceptDelete()`, sous la forme que lui demande le test.
 * La raison change avec la langue courante, comme une phrase de `s()`, pour que le test voie laquelle rend
 * le refus.
 */
class DevObserverUi {

	public static ?array $precondition = NULL;

	public static function apiRoutes(): array {

		if(self::$precondition === NULL) {
			return [];
		}

		return [
			'DELETE plant/{id}' => [
				'precondition' => array_map(fn(string $reason) => $reason.' ('.\L::getLang().')', self::$precondition),
			],
		];

	}

}
?>
