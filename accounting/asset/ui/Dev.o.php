<?php
namespace asset;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'asset' => [
				'title' => s('Immobilisations et amortissements'),
				'description' => s("Vos immobilisations et subventions, avec leur plan d'amortissement et leurs dépréciations.")
			],
			'asset\Asset' => [
				'title' => s('Immobilisations'),
				'plural' => s('immobilisations'),
				'singular' => s('immobilisation'),
				'gender' => 'f',
				'description' => s('Les immobilisations et subventions de votre structure, avec leurs modes et durées d\'amortissement. Les durées sont exprimées en mois. Lire une immobilisation donne aussi son plan d\'amortissement et ses dépréciations.')
			],
			'asset\Amortization' => [
				'title' => s('Dotations aux amortissements'),
				'plural' => s('dotations aux amortissements'),
				'singular' => s('dotation aux amortissements'),
				'gender' => 'f',
				'description' => s('Les dotations calculées pour une immobilisation, économiques ou dérogatoires, rattachées à l\'exercice qui les porte. Embarquées dans le champ amortizations d\'une immobilisation.')
			],
			'asset\Depreciation' => [
				'title' => s('Dépréciations'),
				'plural' => s('dépréciations'),
				'singular' => s('dépréciation'),
				'gender' => 'f',
				'description' => s('Les dépréciations constatées sur une immobilisation, et leur date de reprise le cas échéant. Embarquées dans le champ depreciations d\'une immobilisation.')
			],
			'asset\Revision' => [
				'title' => s('Révisions de plan'),
				'plural' => s('révisions de plan'),
				'singular' => s('révision de plan'),
				'gender' => 'f',
				'description' => s('Les décisions qui ont modifié le plan d\'amortissement d\'une immobilisation en cours de vie : durée, valeur, valeur résiduelle ou dépréciation. Chacune est rattachée à l\'exercice qui l\'a prise et porte la base du segment ouvert à cette date. Embarquées dans le champ revisions d\'une immobilisation.')
			],
			'asset\Allocation' => [
				'title' => s('Affectations de subvention'),
				'plural' => s('affectations de subvention'),
				'singular' => s('affectation de subvention'),
				'gender' => 'f',
				'description' => s('La part d\'une subvention affectée à un bien qu\'elle finance, et ce qui en a déjà été viré au résultat. Une affectation n\'est rattachée à aucun exercice : elle dure tant que le bien est là, chaque exercice ne faisant qu\'avancer amountRecovered. Embarquées dans les champs allocations et grants d\'une immobilisation.')
			]
		];

	}

	/**
	 * Les champs que le compte, la tenue de la comptabilité ou la TVA de la structure peut fixer, avec ce qu'il faut
	 * envoyer alors, puis les collections embarquées dans une immobilisation lue par son identifiant. Les exemples
	 * décrivent un même bien, amorti sur cinq ans.
	 */
	public static function apiFields(): array {

		return [
			'asset\Revision' => [
				'fiscalDurationOld' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => 60,
					'description' => s("Durée de l'amortissement fiscal avant la révision, en mois. Quand elle est différente de durationOld, la révision n'a pas changé la durée fiscale. Quand elle est égale, la révision a en général changé les deux durées. La durée fiscale actuelle est dans fiscalDuration. Vaut null si l'immobilisation n'a pas d'amortissement fiscal, si la révision ne porte pas sur la durée, ou si la durée précédente n'a pas été enregistrée."),
				],
			],
			'asset\Asset' => [
				'accountNumber' => [
					'type' => 'string',
					'nullable' => TRUE,
					'example' => \account\AccountSetting::TANGIBLE_ASSETS_CLASS.'54',
					'description' => s("Compte de l'immobilisation, en classe 2, ou de la subvention d'équipement, en classe {value}", \account\AccountSetting::GRANT_ASSET_CLASS),
				],
				'accountLabel' => [
					'type' => 'string',
					'nullable' => TRUE,
					'example' => \account\AccountSetting::TANGIBLE_ASSETS_CLASS.'540000',
					'description' => s("Numéro de compte de l'immobilisation, qui commence par accountNumber. Au livre des recettes, envoyez null."),
				],
				'value' => [
					'type' => 'number',
					'example' => 12000,
					'description' => s("Valeur d'acquisition"),
				],
				'residualValue' => [
					'type' => 'number',
					'example' => 0,
					'description' => s("Valeur résiduelle"),
				],
				'acquisitionDate' => [
					'type' => 'string',
					'format' => 'date',
					'nullable' => TRUE,
					'example' => '2026-04-15',
					'description' => s("Date d'acquisition. Pour une immobilisation en cours, envoyez null."),
				],
				'acquisitionVat' => [
					'type' => 'boolean',
					'nullable' => TRUE,
					'example' => FALSE,
					'description' => s("Vrai si la TVA a été déduite à l'achat, null si vous ne le savez pas. Quand la structure n'était pas redevable de la TVA à la date d'acquisition, envoyez null."),
				],
				'economicMode' => [
					'type' => 'string',
					'nullable' => TRUE,
					'enum' => [Asset::LINEAR, Asset::DEGRESSIVE, Asset::WITHOUT],
					'example' => Asset::LINEAR,
					'description' => s("Mode de l'amortissement économique, linear pour un amortissement linéaire, degressive pour un amortissement dégressif ou without sans amortissement. Au livre des recettes ou pour une immobilisation en cours, envoyez null."),
				],
				'economicDuration' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => 60,
					'description' => s("Durée de l'amortissement économique, en mois"),
				],
				'economicAmortization' => [
					'type' => 'number',
					'example' => 0,
					'description' => s("Montant déjà amorti à la date de reprise, d'après le dernier bilan. Quand resumeDate est null, envoyez 0. Avec une date de reprise, 0 est remplacé à la création par le montant calculé d'après le plan d'amortissement. Si rien n'était amorti, envoyez de nouveau 0 par PUT. Pour une immobilisation qui peut avoir des amortissements dérogatoires, par exemple avec une durée fiscale plus courte ou une valeur résiduelle, envoyez 0 à la création, puis corrigez le montant dans Ouvretaferme. Quand un montant est enregistré, une modification qui rend ces amortissements possibles est refusée. Faites-la dans Ouvretaferme."),
				],
				'fiscalMode' => [
					'type' => 'string',
					'nullable' => TRUE,
					'enum' => [Asset::LINEAR, Asset::DEGRESSIVE, Asset::WITHOUT],
					'example' => Asset::LINEAR,
					'description' => s("Mode de l'amortissement fiscal, avec les mêmes valeurs que economicMode. Au livre des recettes ou pour une immobilisation en cours, envoyez null."),
				],
				'fiscalDuration' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => 60,
					'description' => s("Durée de l'amortissement fiscal, en mois. Au livre des recettes, envoyez null pour une immobilisation sans amortissement fiscal, comme un terrain."),
				],
				'isExcess' => [
					'type' => 'boolean',
					'example' => FALSE,
					'description' => s("Vrai quand le plan d'amortissement fiscal est distinct du plan économique. Ce champ est calculé et en lecture seule."),
				],
				'resumeDate' => [
					'type' => 'string',
					'format' => 'date',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Premier jour de l'exercice ouvert où reprendre une immobilisation déjà amortie en partie, ou null"),
				],
				'amortizations' => [
					'type' => 'array',
					'description' => s("Plan d'amortissement, une dotation par exercice"),
					'items' => ['$ref' => '#/components/schemas/Amortization'],
				],
				'depreciations' => [
					'type' => 'array',
					'description' => s("Dépréciations constatées, et leur reprise le cas échéant"),
					'items' => ['$ref' => '#/components/schemas/Depreciation'],
				],
				'revisions' => [
					'type' => 'array',
					'description' => s("Révisions du plan d'amortissement, dans l'ordre où elles ont été décidées"),
					'items' => ['$ref' => '#/components/schemas/Revision'],
				],
				'allocations' => [
					'type' => 'array',
					'description' => s("Sur une subvention, les biens qu'elle finance et la part affectée à chacun"),
					'items' => ['$ref' => '#/components/schemas/Allocation'],
				],
				'grants' => [
					'type' => 'array',
					'description' => s("Sur un bien, les subventions qui le financent et la part affectée par chacune"),
					'items' => ['$ref' => '#/components/schemas/Allocation'],
				],
			],
		];

	}

	public static function apiRoutes(): array {

		return [
			'PUT asset/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez plus modifier une immobilisation sortie de l'actif."),
					'accept_update_all' => s("Vous ne pouvez plus modifier une immobilisation déjà amortie ou dépréciée en comptabilité, ou qui figure au bilan d'un exercice clôturé, ni une immobilisation en cours déjà mise en service."),
					'fiscal_amortization_before' => s("Modifiez dans Ouvretaferme une immobilisation qui a un cumul d'amortissements déduits avant le régime réputé."),
				],
			],
		];

	}

}
?>
