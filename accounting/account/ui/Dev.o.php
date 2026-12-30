<?php
namespace account;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'account' => [
				'title' => s('Comptabilité générale'),
				'description' => s('Les exercices et le plan comptable de votre comptabilité, auxquels sont rattachées les écritures.')
			],
			'account\Account' => [
				'title' => s('Plan comptable'),
				'plural' => s('comptes comptables'),
				'singular' => s('compte comptable'),
				'gender' => 'm',
				'description' => s('Le plan comptable de votre structure : les comptes utilisés dans les écritures, rattachés à un exercice comptable.')
			]
		];

	}

	public static function apiFields(): array {

		return [
			'account\Account' => [
				'vatRate' => ['type' => 'number', 'nullable' => TRUE, 'example' => 20.0, 'description' => s("Taux de TVA du compte en pourcentage, par exemple 20 ou 5.5, choisi parmi les taux de TVA de la structure")],
			]
		];

	}

	public static function apiRoutes(): array {

		return [
			'PUT account/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez plus modifier un numéro de compte d'un exercice clôturé."),
				],
			],
			'DELETE account/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez supprimer qu'un numéro de compte personnalisé encore inutilisé, dans un exercice qui n'est pas clôturé."),
				],
			],
		];

	}

}
?>
