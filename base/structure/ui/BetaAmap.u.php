<?php
namespace structure;

// Ce que la statistique de l'administration lit des candidatures reçues avant l'ouverture de l'AMAP à tous.
class BetaAmapUi {

	public static function p(string $property): \PropertyDescriber {

		$d = BetaAmap::model()->describer($property);

		switch($property) {

			case 'size' :
				$d->values = [
					BetaAmap::LESS_30 => s("Moins de 30"),
					BetaAmap::FROM_30 => s("De 30 à 59"),
					BetaAmap::FROM_60 => s("De 60 à 99"),
					BetaAmap::FROM_100 => s("100 ou plus"),
				];
				break;

		}

		return $d;

	}

}
?>
