<?php
namespace selling;

/**
 * Ce que la vente dit au champ de saisie : ses clients, chacun un lien vers le formulaire « Nouvelle vente » à son
 * nom (`SaleIntentionLib`). La liste pose ses libellés et ses détails en `textContent`.
 */
class SaleIntentionUi extends \entry\IntentionUi {

	public static function getLabel(): string {
		return s("Vente");
	}

	public static function getVignette(): ?array {
		return ['label' => self::getLabel(), 'icon' => 'basket3'];
	}

	public static function getKnownKind(): ?string {
		return 'customer';
	}

	/**
	 * Les clients, ou le lien pour en créer un s'il n'y en a aucun. Un client nommé par la phrase reste seul dans la
	 * liste, et se choisit comme les autres.
	 */
	public static function getResults(\structure\Structure $eStructure, array $reading, \Collection $cElement, \Collection $cAction): array {

		if($reading['object']->notEmpty()) {
			return [self::getCustomerResult($eStructure, $reading['object'])];
		}

		if($cElement->empty() and $reading['pending'] === NULL) {
			return [
				[
					'group' => self::getObjectPlaceholder(),
					'label' => s("Vous n'avez encore aucun client."),
					'notice' => TRUE,
				],
				self::getCustomerCreate($eStructure, self::getObjectPlaceholder()),
			];
		}

		$partial = self::getPartial($cElement);

		$results = [];

		foreach($cElement as $eCustomer) {
			$results[] = self::getCustomerResult($eStructure, $eCustomer) + $partial;
		}

		return $results;

	}

	private static function getCustomerResult(\structure\Structure $eStructure, Customer $eCustomer): array {

		return [
			'group' => self::getObjectPlaceholder(),
			'label' => $eCustomer['name'],
			'value' => 'object:'.$eCustomer['id'],
			'detail' => CustomerUi::getType($eCustomer),
			'url' => '/selling/sale:createCollection?structure='.$eStructure['id'].'&customer='.$eCustomer['id'],
		];

	}

	// Le client nommé ouvre son formulaire : la phrase n'attend plus rien.
	public static function getAwaitedStep(): string {
		return 'customer';
	}

	// L'import d'une vente faite ailleurs, en tête de la liste, en plus du bouton de l'en-tête des ventes : la
	// ligne mène où mène le bouton, au dépôt, où le téléphone propose aussi de prendre la photo, ou sans l'offre à la
	// page des ventes à importer, sans ami de l'offre à côté du cachet, qui suffit (décidé le 2026-11-16). L'icône du
	// dépôt vit dans la seconde ligne, jamais dans `icon` ou `vignette`, qui feraient réserver une colonne vide à toutes
	// les lignes de la liste. Seul le dépôt reçoit un fichier glissé
	// (`drop`) : la page sans l'offre n'a pas où le remettre (décidé le 2026-11-15).
	public static function getAttach(\structure\Structure $eStructure, string $attach): array {

		$result = [
			'group' => self::getLabel(),
			'label' => s("Importer une vente depuis un fichier"),
			'stamp' => s("Bêta"),
			'value' => 'attach',
		];

		return match($attach) {
			SaleIntentionLib::ATTACH_DEPOSIT => $result + ['url' => \structure\StructureUi::urlConnected('/external/document:create', $eStructure), 'drop' => TRUE, 'sub' => \Asset::icon('cloud-upload').' '.s("Photos, PDF ou feuille AmapJ (.xls)")],
			SaleIntentionLib::ATTACH_PREVIEW => $result + ['url' => \external\DocumentUi::urlWaiting($eStructure), 'sub' => s("Photos, PDF ou feuille AmapJ (.xls)")],
		};

	}

	// Le document importé nomme lui-même son client : la ligne se propose tant que la phrase n'en a pas. Une frappe
	// cherche un client, et la liste ne propose alors que ce qu'elle trouve.
	public static function hasAttach(array $reading): bool {
		return ($reading['object']->empty() and $reading['pending'] === NULL);
	}

	public static function getPlaceholder(array $reading, string $step): string {

		return match($step) {
			'object' => self::getObjectPlaceholder(),
			'customer' => '',
		};

	}

	public static function getObjectPlaceholder(): string {
		return s("Quel client ?");
	}

	public static function getRefusal(array $reading): ?string {

		$refusal = $reading['refusal'];

		return match($refusal['reason']) {
			'object' => s("Aucun client ne s'appelle « {value} ».", $refusal['value']),
			'inactive' => s("La fiche client de {value} est désactivée.", $refusal['object']['name']),
			'unclaimed' => s("Un mot de la saisie n'est pas compris."),
			default => NULL,
		};

	}

	/**
	 * Ce qui se corrige ailleurs : le client à créer, ou à réactiver. Des mots que la vente ne lit pas après un
	 * client lu laissent son lien, qui mène à son formulaire : la vente ne s'écrit pas depuis le champ.
	 */
	public static function getRefusalResults(\structure\Structure $eStructure, array $reading): array {

		return match($reading['refusal']['reason']) {
			'object' => [self::getCustomerCreate($eStructure, s("À corriger"))],
			'unclaimed' => $reading['object']->empty() ? [] : [self::getCustomerResult($eStructure, $reading['object'])],
			'inactive' => [[
				'group' => s("À corriger"),
				'label' => s("Ouvrir la fiche de {value}", $reading['refusal']['object']['name']),
				'value' => 'customer',
				'url' => CustomerUi::url($reading['refusal']['object']),
			]],
			default => [],
		};

	}

	/**
	 * Le groupe suit ce qui précède : sous la question quand il n'y a encore aucun client, sous « À corriger »
	 * quand la phrase nomme un client qui n'existe pas.
	 */
	private static function getCustomerCreate(\structure\Structure $eStructure, string $group): array {

		return [
			'group' => $group,
			'label' => s("Nouveau client"),
			'value' => 'customer',
			'url' => '/selling/customer:create?structure='.$eStructure['id'],
		];

	}

	public static function getObjectIcon(\Element $eElement): ?string {
		return NULL;
	}

	// La vente s'écrit par son formulaire, jamais par le champ (`SaleIntentionLib::resolve()`) : ni bouton, ni
	// pastille d'écriture ou d'annulation.
	public static function getWriteLabel(array $reading): string {
		throw new \UnsupportedException();
	}

	public static function getWriteDetail(array $reading): string {
		throw new \UnsupportedException();
	}

	public static function getWriteToast(array $reading): array {
		throw new \UnsupportedException();
	}

	public static function getWriteEvent(\structure\Structure $eStructure, array $reading): array {
		throw new \UnsupportedException();
	}

	public static function getCancelToast(array $cancellation): array {
		throw new \UnsupportedException();
	}

	public static function getCancelEvent(\structure\Structure $eStructure, array $cancellation): array {
		throw new \UnsupportedException();
	}

}
?>
