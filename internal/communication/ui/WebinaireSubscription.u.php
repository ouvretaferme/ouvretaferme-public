<?php
namespace communication;

class WebinaireSubscriptionUi {

	public static function p(string $property): \PropertyDescriber {

		$d = WebinaireSubscription::model()->describer($property, [
			'firstName' => s("Prénom"),
			'lastName' => s("Nom"),
			'date' => s("Session choisie"),
			'email' => s("E-mail"),
		]);

		switch($property) {

			case 'date' :
				$d->field = 'select';
				$d->required = TRUE;
				break;

		}

		return $d;

	}

}
