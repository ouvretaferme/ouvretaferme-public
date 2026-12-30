<?php
namespace payment;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'payment' => [
				'title' => s('Règlements'),
				'description' => s('Comment vos clients vous règlent : les modes de règlement que vous acceptez, et ce qui a été encaissé sur vos ventes et vos factures.')
			],
			'payment\Method' => [
				'title' => s('Modes de règlement'),
				'plural' => s('modes de règlement'),
				'singular' => s('mode de règlement'),
				'gender' => 'm',
				'description' => s('Les modes de règlement acceptés par votre structure (espèces, carte, virement...), référencés par vos ventes, vos cahiers de caisse et vos écritures comptables. Seuls ceux que vous avez ajoutés vous-même peuvent être supprimés.')
			],
			'payment\Payment' => [
				'title' => s('Encaissements'),
				'plural' => s('encaissements'),
				'singular' => s('encaissement'),
				'gender' => 'm',
				'description' => s('Ce qui a été encaissé, toutes ventes et factures confondues : montant, mode de règlement, état et date de règlement. En lecture seule. Un règlement appartient à la vente ou à la facture qu\'il solde, et vous l\'enregistrez depuis celle-ci.')
			]
		];

	}

	public static function apiFields(): array {

		$restriction = fn(string $description) => ['type' => 'array', 'items' => ['type' => 'integer', 'format' => 'int64'], 'example' => [], 'description' => $description.' '.s("Seule une clé, ou une personne qui gère la structure, reçoit cette liste.")];

		return [
			'payment\Method' => [
				'limitCustomers' => $restriction(s("Clients à qui vous réservez ce mode de règlement dans vos boutiques en ligne, une liste vide sinon. Identifiants d'éléments `{value}`.", 'Customer')),
				'limitGroups' => $restriction(s("Groupes de clients à qui vous réservez ce mode de règlement dans vos boutiques en ligne, une liste vide sinon. Identifiants d'éléments `{value}`.", 'CustomerGroup')),
				'excludeCustomers' => $restriction(s("Clients à qui vous ne proposez pas ce mode de règlement dans vos boutiques en ligne, une liste vide sinon. Identifiants d'éléments `{value}`.", 'Customer')),
				'excludeGroups' => $restriction(s("Groupes de clients à qui vous ne proposez pas ce mode de règlement dans vos boutiques en ligne, une liste vide sinon. Identifiants d'éléments `{value}`.", 'CustomerGroup')),
			],
		];

	}

	public static function apiRoutes(): array {

		return [
			'POST paymentMethod' => [
				'precondition' => [
					'accept_create' => s("Une ferme école ne peut pas créer de mode de règlement."),
				],
			],
			'PUT paymentMethod/{id}' => [
				'precondition' => [
					'accept_update' => s("Une ferme école ne peut pas modifier ses modes de règlement."),
				],
			],
			'DELETE paymentMethod/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez supprimer que les modes de règlement que vous avez ajoutés vous-même."),
				],
			],
		];

	}

}
?>
