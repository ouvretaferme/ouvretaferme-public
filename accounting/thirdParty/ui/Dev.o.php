<?php
namespace thirdParty;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'thirdParty\ThirdParty' => [
				'title' => s('Tiers'),
				'plural' => s('tiers'),
				'singular' => s('tiers'),
				'gender' => 'm',
				'description' => s('Les tiers (clients, fournisseurs...) de votre structure, référencés par les comptes comptables et les écritures.')
			]
		];

	}

	public static function apiFields(): array {

		return [
			'thirdParty\ThirdParty' => [
				'siret' => ['type' => 'string', 'minLength' => 1, 'nullable' => TRUE, 'example' => '00000001800010', 'description' => s("Numéro SIRET, 14 chiffres. Les espaces sont retirés.")],
				'siren' => ['type' => 'string', 'minLength' => 1, 'nullable' => TRUE, 'example' => '000000018', 'description' => s("Numéro SIREN, 9 chiffres. Les espaces sont retirés.")],
			],
		];

	}

	public static function apiRoutes(): array {

		return [
			'DELETE thirdParty/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez plus supprimer un tiers déjà utilisé dans votre comptabilité ou votre facturation."),
				],
			],
		];

	}

}
?>
