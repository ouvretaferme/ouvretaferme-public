<?php
namespace journal;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'journal' => [
				'title' => s('Livre-journal'),
				'description' => s('Le livre-journal de votre structure, avec ses journaux, ses écritures et ses trames de saisie.')
			],
			'journal\JournalCode' => [
				'title' => s('Journaux'),
				'plural' => s('journaux'),
				'singular' => s('journal'),
				'gender' => 'm',
				'description' => s('Les journaux de votre structure (achats, ventes, banque…), utilisés pour classer les écritures.')
			],
			'journal\Pattern' => [
				'title' => s('Trames'),
				'plural' => s('trames'),
				'singular' => s('trame'),
				'gender' => 'f',
				'description' => s('Une ventilation enregistrée une fois pour toutes. Avec un montant et une date, vous en tirez plusieurs écritures. Chaque ligne d\'une trame indique le compte, le sens, la part du montant et la TVA. Une trame peut aussi avoir une part privée, et des tiers pour lesquels elle est proposée en tête de liste à la saisie. Les lignes sont envoyées avec la trame, remplacent les précédentes, et leur cohérence est vérifiée sur l\'ensemble.')
			],
			'journal\Operation' => [
				'title' => s('Écritures comptables'),
				'plural' => s('écritures comptables'),
				'singular' => s('écriture comptable'),
				'gender' => 'f',
				'description' => s('Les écritures du livre-journal, en lecture seule. Une écriture appartient toujours à un groupe équilibré, vous ne pouvez donc pas la créer ligne à ligne.')
			]
		];

	}

	/** Les rattachements d'une écriture et les listes d'une trame, qu'aucune colonne ne porte, et la part privée d'une trame. */
	public static function apiFields(): array {

		// La ligne d'une trame n'a pas de route, donc aucun schéma nommé : sa forme se décrit ici, et
		// une référence `#/components/schemas/PatternLine` ne désignerait rien. L'exemple est une ligne sans TVA,
		// que toute structure peut envoyer.
		$line = [
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Identifiant de la ligne à modifier, parmi celles de la trame, absent pour une ligne à créer")],
				'position' => ['type' => 'integer', 'description' => s("Rang d'affichage, posé d'après l'ordre de la liste envoyée")],
				'accountNumber' => ['type' => 'string', 'example' => '627', 'description' => s("Compte du plan comptable où la ligne est imputée")],
				'accountLabel' => ['type' => 'string', 'example' => '62700000', 'description' => s("Numéro de compte, qui commence par les chiffres du compte choisi")],
				'description' => ['type' => 'string', 'nullable' => TRUE, 'example' => s("Frais bancaires"), 'description' => s("Libellé repris sur l'écriture produite")],
				'type' => ['type' => 'string', 'enum' => [\journal\PatternLine::DEBIT, \journal\PatternLine::CREDIT], 'example' => \journal\PatternLine::DEBIT, 'description' => s("Sens de la ligne")],
				'amountMode' => [
					'type' => 'string',
					'enum' => [\journal\PatternLine::FULL, \journal\PatternLine::PERCENTAGE, \journal\PatternLine::REMAINING, \journal\PatternLine::VAT_COMPLEMENT, \journal\PatternLine::FIXED_AMOUNT],
					'example' => \journal\PatternLine::FULL,
					'description' => s("Ce que la ligne prend du montant d'entrée : tout, une part, ce qui reste, la part de TVA non déduite des autres lignes, ou un montant fixe hors taxes"),
				],
				'amountValue' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Part du montant en pourcentage, sur une ligne qui en prend une part")],
				'amountFixed' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Montant fixe hors taxes de la ligne, retiré du montant d'entrée avant les autres lignes")],
				'vatRate' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Taux de TVA, à défaut celui du compte. Quand la comptabilité est tenue sans TVA, envoyez null.")],
				'vatCoefficient' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Part de la TVA effectivement déduite, en pourcentage. Quand la comptabilité est tenue sans TVA, envoyez null.")],
				'vatRule' => ['type' => 'string', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Règle de TVA, à défaut celle du compte. Quand la comptabilité est tenue sans TVA, envoyez null.")],
			],
		];

		$thirdParties = ['type' => 'array', 'items' => ['type' => 'integer', 'format' => 'int64']];

		return [
			'journal\Pattern' => [
				'privateShare' => [
					'type' => 'number',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Part privée, en pourcentage du montant d'entrée, ou null"),
				],
				'privateAccountNumber' => [
					'type' => 'string',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Compte du plan comptable où la part privée est imputée. Sans part privée, envoyez null."),
				],
				'privateAccountLabel' => [
					'type' => 'string',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Numéro de compte de la part privée, qui commence par privateAccountNumber. Sans part privée, envoyez null."),
				],
				'thirdParties' => $thirdParties + [
					'description' => s("Références des tiers rattachés à la trame, qui la font remonter en tête de liste à la saisie et pré-remplissent le champ quand il n'y en a qu'un."),
				],
				'thirdPartiesList' => $thirdParties + [
					'writeOnly' => TRUE,
					'example' => [],
					'description' => s("Références des tiers à rattacher à la trame. La liste envoyée remplace la précédente, et une liste vide les détache tous."),
				],
				'lines' => [
					'type' => 'array',
					'description' => s("Les lignes de la trame, dans l'ordre d'affichage."),
					'items' => $line,
				],
				'linesList' => [
					'type' => 'array',
					'writeOnly' => TRUE,
					'description' => s("Les lignes de la trame, dans leur ordre d'affichage. La liste envoyée remplace la précédente : une ligne absente est supprimée, une ligne avec son identifiant est modifiée, une ligne sans identifiant est créée. Leur cohérence est vérifiée sur l'ensemble, la trame devant couvrir le montant d'entrée. L'appel est refusé, sans rien écrire, si une ligne n'est pas un objet (Pattern::linesList.object), si une clé est inconnue (property_unknown), si un identifiant n'est pas celui d'une ligne de la trame (Pattern::linesList.unknown) ou s'il est envoyé deux fois (Pattern::linesList.repeated). Quand la comptabilité est tenue sans TVA, une ligne modifiée garde le taux, la part déduite et la règle de TVA qu'elle a déjà, que vous envoyiez null ou les valeurs lues. Si vous changez son compte, ces trois valeurs sont effacées, et vous devez envoyer null."),
					'items' => $line,
				],
			],
			'journal\Operation' => [
				'cashflows' => [
					'type' => 'array',
					'description' => s("Références des opérations bancaires rapprochées de l'écriture, rendues pour une écriture lue seule, jamais dans la liste"),
					'items' => ['type' => 'integer', 'format' => 'int64'],
				],
				'assets' => [
					'type' => 'array',
					'description' => s("Immobilisations rattachées à l'écriture, rendues pour une écriture lue seule, jamais dans la liste, avec le montant rattaché et le type de rattachement."),
					'items' => [
						'type' => 'object',
						'properties' => [
							'asset' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence de l'immobilisation")],
							'amount' => ['type' => 'number', 'description' => s("Montant rattaché")],
							'mode' => [
								'type' => 'string',
								'enum' => [OperationAsset::ADD, OperationAsset::MATCH, OperationAsset::AMORTIZATION, OperationAsset::DISPOSAL, OperationAsset::SETTLEMENT],
								'description' => s("Une dépense qui a augmenté la valeur brute, une écriture qui justifie une valeur déjà déclarée, un mouvement d'amortissement, la sortie du bilan, ou le règlement de la cession et la bascule de sa TVA"),
							],
						],
					],
				],
			],
		];

	}

	public static function apiRoutes(): array {

		return [
			'DELETE journalCode/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez supprimer qu'un journal personnalisé qui ne contient aucune écriture."),
				],
			],
		];

	}

}
?>
