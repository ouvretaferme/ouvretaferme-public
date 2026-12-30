<?php
namespace thirdParty;

class AddressLib {

	public static function checkByThirdParty(ThirdParty $eThirdParty, string $electronicAddress): bool {

		$eThirdParty->expects(['country', 'siren']);

		$scheme = \invoicing\ElectronicAddressLib::extractScheme($electronicAddress);
		$value = \invoicing\ElectronicAddressLib::extractIdentifier($electronicAddress);

		return (
			($scheme === NULL or \invoicing\ElectronicAddressLib::checkScheme($scheme , $eThirdParty['country'])) and
			\invoicing\ElectronicAddressLib::checkValue($value, $eThirdParty['siren'])
		);

	}

	/**
	 * Une adresse sert tant qu'une facture ou un client de la structure la porte, ou une facture électronique
	 * de sa base. Les factures et les clients vivent dans la base commune, avec ceux de toutes les structures :
	 * seule la borne écarte l'adresse qu'une autre structure a posée sur ses propres clients.
	 */
	public static function areAddressesUsed(\structure\Structure $eStructure, array $addresses): bool {

		return (
			\selling\Invoice::model()
				->whereStructure($eStructure)
				->or(
					fn() => $this->whereCustomerElectronicAddress('IN', $addresses),
					fn() => $this->whereStructureElectronicAddress('IN', $addresses),
				)
				->count() > 0 or
			\invoicing\Invoicing::model()
				->or(
					fn() => $this->whereBuyerElectronicAddress('IN', $addresses),
					fn() => $this->whereSellerElectronicAddress('IN', $addresses),
				)
				->count() > 0 or
			\selling\Customer::model()
				->whereStructure($eStructure)
				->whereElectronicAddress('IN', $addresses)
				->count() > 0
		);

	}

}
