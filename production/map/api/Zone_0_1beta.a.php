<?php
namespace map;

class Zone_0_1betaApi extends \ModuleApi {

	public string $scopeName = 'production';
	public string $scopeUsage = 'parcel';

	public function __construct() {

		$this->list(
			'zoneList',
			[
				'season' => Zone::getValidator('seasonFirst'),
			]
		);

		$this->create('zone');
		$this->read('zone/{id}');
		$this->update('zone/{id}');
		$this->delete('zone/{id}');

		$this->element(
			'map\Zone',
			fn() => [
				'id', 'name', 'area', 'coordinates', 'seasonFirst', 'seasonLast'
			]
		);

	}

	public function getList(\ApiData $data): ZoneModel {

		$mZone = $this->getNewModel($data);

		SeasonLib::whereSeason($mZone, $data->get('season'));

		return $mZone;

	}

	public function getNewModel(\ApiData $data): ZoneModel {

		return new ZoneModel()
			->whereStructure($data->eStructure);

	}

	public function getNewElement(\ApiData $data): Zone {

		return new Zone([
			'structure' => $data->eStructure
		]);

	}

	/**
	 * Un contour posté donne sa surface : modifier l'un sans l'autre écrirait une surface qui ne lui correspond plus. Sur une
	 * parcelle tracée, `coordinates: null` efface le contour, il ne se poste avec une surface que pour une parcelle non tracée.
	 * Les saisons vont ensemble : leur cohérence n'est jugée que sur `seasonLast` (Zone::properties(), étape `consistency`).
	 */
	public function getStandalonePropertiesUpdate(\ApiData $data): array {

		return [
			'group' => [
				['seasonFirst', 'seasonLast'],
				['area', 'coordinates'],
			]
		] + parent::getStandalonePropertiesUpdate($data);

	}

}
?>
