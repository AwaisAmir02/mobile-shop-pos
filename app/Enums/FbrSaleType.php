<?php

namespace App\Enums;

/**
 * The "saleType" of a line on an FBR digital invoice, as PRAL's DI API
 * (v1.12, section 9) names it, and the sandbox scenario each is tested
 * under. A product without one is sold at the standard rate.
 */
enum FbrSaleType: string
{
    case Standard = 'standard';
    case Reduced = 'reduced';
    case Exempt = 'exempt';
    case ZeroRated = 'zero_rated';
    case ThirdSchedule = 'third_schedule';
    case MobilePhones = 'mobile_phones';
    case Services = 'services';
    case ServicesFed = 'services_fed';
    case GoodsFed = 'goods_fed';
    case ProcessingConversion = 'processing_conversion';
    case Steel = 'steel';
    case ShipBreaking = 'ship_breaking';
    case TollManufacturing = 'toll_manufacturing';
    case Petroleum = 'petroleum';
    case Electricity = 'electricity';
    case GasToCng = 'gas_to_cng';
    case Telecom = 'telecom';
    case ElectricVehicle = 'electric_vehicle';
    case Cement = 'cement';
    case PotassiumChlorate = 'potassium_chlorate';
    case Cng = 'cng';
    case Sro297 = 'sro_297';
    case NonAdjustable = 'non_adjustable';
    case CottonGinners = 'cotton_ginners';

    /** The text FBR expects in "saleType". */
    public function fbrName(): string
    {
        return match ($this) {
            self::Standard => 'Goods at standard rate (default)',
            self::Reduced => 'Goods at Reduced Rate',
            self::Exempt => 'Exempt Goods',
            self::ZeroRated => 'Goods at zero-rate',
            self::ThirdSchedule => '3rd Schedule Goods',
            self::MobilePhones => 'Mobile Phones',
            self::Services => 'Services',
            self::ServicesFed => 'Services (FED in ST Mode)',
            self::GoodsFed => 'Goods (FED in ST Mode)',
            self::ProcessingConversion => 'Processing/ Conversion of Goods',
            self::Steel => 'Steel Melting and re-rolling',
            self::ShipBreaking => 'Ship breaking',
            self::TollManufacturing => 'Toll Manufacturing',
            self::Petroleum => 'Petroleum Products',
            self::Electricity => 'Electricity Supply to Retailers',
            self::GasToCng => 'Gas to CNG stations',
            self::Telecom => 'Telecommunication services',
            self::ElectricVehicle => 'Electric Vehicle',
            self::Cement => 'Cement /Concrete Block',
            self::PotassiumChlorate => 'Potassium Chlorate',
            self::Cng => 'CNG Sales',
            self::Sro297 => 'Goods as per SRO.297(I)/2023',
            self::NonAdjustable => 'Non-Adjustable Supplies',
            self::CottonGinners => 'Cotton Ginners',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Standard => 'Standard rate (most goods)',
            self::Reduced => 'Reduced rate',
            self::Exempt => 'Exempt',
            self::ZeroRated => 'Zero-rated',
            self::ThirdSchedule => '3rd Schedule (tax on printed retail price)',
            self::MobilePhones => 'Mobile phones',
            default => $this->fbrName(),
        };
    }

    /** Charged at no tax, so it can't sit on a bill the till taxes at one rate. */
    public function untaxed(): bool
    {
        return $this === self::Exempt || $this === self::ZeroRated;
    }

    /**
     * The sandbox scenario a line of this type is tested under. Standard,
     * reduced and 3rd Schedule goods have their own scenarios when a
     * registered retailer sells them to the end consumer.
     */
    public function scenario(bool $registeredBuyer, bool $retailer): string
    {
        return match ($this) {
            self::Standard => $retailer ? 'SN026' : ($registeredBuyer ? 'SN001' : 'SN002'),
            self::Reduced => $retailer ? 'SN028' : 'SN005',
            self::ThirdSchedule => $retailer ? 'SN027' : 'SN008',
            self::Steel => 'SN003',
            self::ShipBreaking => 'SN004',
            self::Exempt => 'SN006',
            self::ZeroRated => 'SN007',
            self::CottonGinners => 'SN009',
            self::Telecom => 'SN010',
            self::TollManufacturing => 'SN011',
            self::Petroleum => 'SN012',
            self::Electricity => 'SN013',
            self::GasToCng => 'SN014',
            self::MobilePhones => 'SN015',
            self::ProcessingConversion => 'SN016',
            self::GoodsFed => 'SN017',
            self::ServicesFed => 'SN018',
            self::Services => 'SN019',
            self::ElectricVehicle => 'SN020',
            self::Cement => 'SN021',
            self::PotassiumChlorate => 'SN022',
            self::Cng => 'SN023',
            self::Sro297 => 'SN024',
            self::NonAdjustable => 'SN025',
        };
    }
}
