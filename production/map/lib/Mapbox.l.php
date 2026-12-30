<?php
namespace map;

class MapboxLib {

	public static function getGeocodingPlaces(string $query, array $arguments = []): array {

		$arguments += [
			'q' => $query,
			'autocomplete' => 'true',
			'language' => 'fr',
			'types' => 'place',
			'limit' => 20
		];

		$response = self::call('/search/geocode/v6/forward', $arguments);

		return $response['features'] ?? [];

	}

	public static function getGeocodingPlaceByLngLat(array $lngLat, array $arguments = []): ?array {

		$arguments += [
			'longitude' => $lngLat[0],
			'latitude' => $lngLat[1],
			'language' => 'fr',
			'types' => 'place',
			'limit' => 1
		];

		$response = self::call('/search/geocode/v6/reverse', $arguments);

		return $response['features'][0] ?? NULL;

	}

	/**
	 * La réponse de Mapbox, vide quand il ne répond pas. Chaque frappe dans un champ de lieu en demande une : un
	 * délai de 6 s au lieu des 30 s de `CurlLib`, et aucune exception, pour qu'une panne de Mapbox ne tienne ni ne
	 * fasse échouer les processus qui l'attendent.
	 */
	protected static function call(string $uri, array $arguments = []): array {

		$arguments['access_token'] = MapSetting::$mapboxToken;

		$url = 'https://api.mapbox.com'.$uri;

		try {

			$values = new \util\CurlLib()->exec($url, $arguments, options: [
				CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_TIMEOUT => 6
			]);

		} catch(\Exception) {
			return [];
		}

		$response = json_decode($values, TRUE);

		return is_array($response) ? $response : [];

	}

}
