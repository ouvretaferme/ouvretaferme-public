<?php
namespace payment;

/**
 * Les moyens de paiement sont propres à chaque structure : ceux du catalogue commun (structure NULL)
 * lui sont recopiés à sa création (MethodLib::duplicateForStructure()), et ne sont donc jamais rendus
 * tels quels. Seul un moyen de paiement ajouté à la main (fqn NULL) se supprime, cf Method::acceptDelete().
 */
class Method_0_1betaApi extends \ModuleApi {

	public string $scopeName = 'commercialisation';
	public string $scopeUsage = 'sales';

	public function __construct() {

		$this->list(
			'paymentMethodList',
			[
				'?status' => Method::getValidator('status'),
				'?online' => Method::getValidator('online'),
			]
		);

		$this->create('paymentMethod');
		$this->read('paymentMethod/{id}');
		$this->update('paymentMethod/{id}');

		$this->delete('paymentMethod/{id}');

		$this->element(
			'payment\Method',
			fn(\ApiData $data, Method $e) => [
				'id', 'name', 'fqn', 'online', 'status',
				// Écrites par `paymentMethod/{id}` pour la carte en ligne et le virement : sans elles, un client renverrait des
				// listes vides et ouvrirait à tous un mode réservé
				...(self::canReadRestrictions($data, $e) ? ['limitCustomers', 'limitGroups', 'excludeCustomers', 'excludeGroups'] : [])
			]
		);

	}

	/**
	 * Les clients et les groupes à qui un mode est réservé ou refusé ne sortent que pour qui peut l'écrire, comme sur son
	 * écran (`payment/method:update`). Pour un vendeur en caisse, les champs manquent : une liste vide lui dirait que le
	 * mode est ouvert à tous. Une clé agit sous le compte d'API, membre de rien, que `Method::canWrite()` refuserait :
	 * `ApiData::canAdminister()` l'admet, et refuse tout jeton d'une personne, que `canWrite()` juge.
	 */
	private static function canReadRestrictions(\ApiData $data, Method $e): bool {

		return (
			$data->canAdminister() or
			$e->canWrite()
		);

	}

	public function getList(\ApiData $data): MethodModel {

		return $this->getNewModel($data)
			->whereStatus(fn() => $data->get('status'), if: $data->exists('status'))
			->whereOnline(fn() => $data->get('online'), if: $data->exists('online'));

	}

	public function getNewModel(\ApiData $data): MethodModel {

		return new MethodModel()
			->whereStructure($data->eStructure);

	}

	public function getNewElement(\ApiData $data): Method {

		return new Method([
			'structure' => $data->eStructure
		]);

	}

}
?>
