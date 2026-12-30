<?php
namespace cash;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'cash' => [
				'title' => s('Cahiers de caisse'),
				'description' => s("Vos cahiers de caisse, chacun rattaché à un mode de règlement, et leurs opérations.")
			],
			'cash\Register' => [
				'title' => s('Cahier'),
				'plural' => s('cahiers de caisse'),
				'singular' => s('cahier de caisse'),
				'gender' => 'm',
				'description' => s('Les cahiers de caisse de votre structure, chacun rattaché à un mode de règlement. Au livre des recettes, hasAccounts n\'est pas modifiable, et vous ne pouvez modifier accountNumber et bankAccountNumber, ensemble ou séparément, que sur un cahier Stripe tenu sur un compte 53, tant qu\'un exercice ouvert est en comptabilité complète.')
			],
			'cash\Cash' => [
				'title' => s('Opérations de caisse'),
				'plural' => s('opérations de caisse'),
				'singular' => s('opération de caisse'),
				'gender' => 'f',
				'description' => s('Les opérations d\'un cahier de caisse. Elles ne peuvent pas être créées par l\'API, et viennent le plus souvent d\'une vente, d\'un rapprochement bancaire ou d\'une transaction Stripe. Le statut du justificatif (proofStatus) n\'est rendu qu\'aux structures qui ont accès aux justificatifs.')
			]
		];

	}

	/** L'exemple d'un numéro de compte est un compte que la validation du cahier accepte, et non un texte quelconque. */
	public static function apiFields(): array {

		return [
			'cash\Cash' => [
				'accountNumber' => ['type' => 'string', 'nullable' => TRUE, 'example' => \account\AccountSetting::CHARGE_BUY_ACCOUNT_CLASS.'1', 'description' => s("Numéro de compte de l'opération. Avec associate, l'associé d'un apport ou d'un prélèvement, envoyez un de ses comptes courants, ou null.")],
				'associate' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Associé à qui appartient le compte courant accountNumber d'un apport ou d'un prélèvement, et null pour toute autre opération. Pour changer d'associé, changez ce champ et laissez accountNumber à sa valeur actuelle. Si vous envoyez null, l'associé est celui du compte accountNumber. Identifiant d'un élément `{value}`.", 'ThirdParty')],
				'amountExcludingVat' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Montant hors taxes. Pour une opération enregistrée sans TVA, comme toutes celles d'une structure qui n'est pas redevable de la TVA à leur date, envoyez null.")],
				'vat' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Montant de la TVA. Pour une opération enregistrée sans TVA, envoyez null.")],
				'vatRate' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Taux de TVA, en pourcentage. Pour une opération enregistrée sans TVA, envoyez null.")],
				'vatAutoLiquidation' => ['type' => 'boolean', 'description' => s("Vrai pour un bien acheté dans un autre pays de l'Union européenne et ramené en France, quand le vendeur a facturé sans TVA en indiquant que l'acheteur la déclare. La structure doit alors la TVA du bien et la déduit. Le champ vat porte cette TVA, au taux vatRate, et amountIncludingVat vaut amountExcludingVat. L'API ne modifie pas ce champ, et refuse sur une telle écriture des montants qui ne suivent pas cette règle.")],
			],
			'cash\Register' => [
				// À true, parce que les exemples des deux numéros sont refusés sur un cahier qui n'en tient pas
				'hasAccounts' => ['type' => 'boolean', 'example' => TRUE, 'description' => s("Enregistrer des numéros de compte pour les opérations de caisse. Envoyez true avec accountNumber et bankAccountNumber.")],
				'accountNumber' => ['type' => 'string', 'nullable' => TRUE, 'example' => \account\AccountSetting::CASH_SUB_ACCOUNT_CLASS, 'description' => s("Numéro du compte de la caisse, dans l'une des classes {value}. Obligatoire quand hasAccounts est à true. Avec hasAccounts à false, envoyez null.", join(', ', CashSetting::CLASSES))],
				'bankAccountNumber' => ['type' => 'string', 'nullable' => TRUE, 'example' => \account\AccountSetting::BANK_ACCOUNT_CLASS, 'description' => s("Numéro de compte par défaut des dépôts et retraits bancaires, dans l'une des classes {value}. Vous pouvez l'omettre à la création, il est obligatoire à la mise à jour quand hasAccounts est à true, sauf s'il est déjà à null et que hasAccounts ne change pas. Avec hasAccounts à false, envoyez null.", join(', ', CashSetting::BANK_CLASSES))],
			]
		];

	}

	public static function apiRoutes(): array {

		return [
			'POST register' => [
				'precondition' => [
					'accept_create' => s("Indiquez l'adresse de votre structure pour pouvoir créer un cahier de caisse."),
				],
			],
			'PUT cash/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez modifier qu'une opération à valider, saisie dans le cahier et hors d'un exercice clôturé. Sur une opération validée, vous pouvez seulement indiquer le numéro de compte qui lui manque ou la rapprocher d'une opération bancaire."),
				],
			],
			'DELETE cash/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez supprimer qu'une opération à valider, hors d'un exercice clôturé, et jamais celle d'un cahier relié à Stripe ou à SumUp."),
				],
			],
		];

	}

}
?>
