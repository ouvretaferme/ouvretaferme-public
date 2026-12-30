<?php
namespace work;

class Action_0_1betaApi extends \ModuleApi {

	public string $scopeName = 'production';
	public string $scopeUsage = 'tasks';

	public function __construct() {

		$this->list('actionList');

		$this->create('action');
		$this->read('action/{id}');
		$this->update('action/{id}');
		$this->delete('action/{id}');

		$this->element(
			'work\Action',
			fn() => [
				'id', 'name', 'favorite', 'fqn', 'short', 'color', 'pace', 'soil', 'categories', 'methods', 'status'
			],
			[
				'methods' => fn(\ApiData $data, Action $e) => $e['cMethod']->getIds()
			]
		);

	}

	/**
	 * Le calcul de productivité et le travail du sol se jugent d'après la catégorie, que l'écran poste toujours avec eux.
	 * Hors de la catégorie Culture, l'API les refuse (`pace.unavailable`, `soil.unavailable`).
	 * Une intervention protégée ne change ni de catégorie ni de travail du sol (`ActionLib::getPropertiesUpdate()`), et son
	 * calcul de productivité se change seul.
	 */
	public function getStandalonePropertiesUpdate(\ApiData $data): array {

		// La référence de l'API lit la règle sans intervention, et publie le groupe
		if(isset($data->e) and $data->e->isProtected()) {
			return parent::getStandalonePropertiesUpdate($data);
		}

		return [
			'group' => [
				['categories', 'pace', 'soil']
			]
		] + parent::getStandalonePropertiesUpdate($data);

	}

	public function getNewModel(\ApiData $data): ActionModel {

		return new ActionModel()
			->whereStructure($data->eStructure)
			->select([
				'cMethod' => Method::model()
					->select(Method::getSelection())
					->sort('id')
					->delegateCollection('action')
			]);

	}

	public function getNewElement(\ApiData $data): Action {

		return new Action([
			'structure' => $data->eStructure
		]);

	}

}
?>
