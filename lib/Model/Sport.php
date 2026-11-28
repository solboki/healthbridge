<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Model;

/**
 * Names of the sports. The code of a sport is the one of the provider, in
 * lower case with underscores ("trail_running"). The API and the exports
 * give that code as it is.
 */
final class Sport {
	/** @var array<string, string> code => English label, translated by the caller */
	public const LABELS = [
		'running' => 'Running',
		'trail_running' => 'Trail running',
		'treadmill_running' => 'Treadmill running',
		'track_running' => 'Track running',
		'indoor_running' => 'Indoor running',
		'walking' => 'Walking',
		'casual_walking' => 'Walking',
		'speed_walking' => 'Brisk walking',
		'indoor_walking' => 'Indoor walking',
		'hiking' => 'Hiking',
		'mountaineering' => 'Mountaineering',
		'cycling' => 'Cycling',
		'road_biking' => 'Road cycling',
		'mountain_biking' => 'Mountain biking',
		'gravel_cycling' => 'Gravel cycling',
		'indoor_cycling' => 'Indoor cycling',
		'virtual_ride' => 'Virtual ride',
		'e_bike_fitness' => 'Electric bike',
		'e_bike_mountain' => 'Electric mountain bike',
		'swimming' => 'Swimming',
		'lap_swimming' => 'Pool swimming',
		'open_water_swimming' => 'Open water swimming',
		'strength_training' => 'Strength training',
		'indoor_cardio' => 'Cardio',
		'cardio' => 'Cardio',
		'hiit' => 'Interval training',
		'fitness_equipment' => 'Gym',
		'elliptical' => 'Elliptical trainer',
		'stair_climbing' => 'Stair climbing',
		'indoor_rowing' => 'Indoor rowing',
		'rowing' => 'Rowing',
		'yoga' => 'Yoga',
		'pilates' => 'Pilates',
		'breathwork' => 'Breathing exercise',
		'meditation' => 'Meditation',
		'stretching' => 'Stretching',
		'dance' => 'Dance',
		'boxing' => 'Boxing',
		'resort_skiing_snowboarding_ws' => 'Downhill skiing',
		'cross_country_skiing_ws' => 'Cross-country skiing',
		'backcountry_skiing' => 'Ski touring',
		'snow_shoe_ws' => 'Snowshoeing',
		'tennis' => 'Tennis',
		'padel' => 'Padel',
		'badminton' => 'Badminton',
		'golf' => 'Golf',
		'soccer' => 'Football',
		'basketball' => 'Basketball',
		'rock_climbing' => 'Climbing',
		'bouldering' => 'Bouldering',
		'indoor_climbing' => 'Indoor climbing',
		'paddling' => 'Paddling',
		'kayaking' => 'Kayaking',
		'stand_up_paddleboarding' => 'Stand-up paddle',
		'sailing' => 'Sailing',
		'multi_sport' => 'Multisport',
		'other' => 'Other',
	];

	/** A code as providers write them, or "other" for anything else. */
	public static function code(mixed $value): string {
		return is_string($value) && preg_match('/^[a-z0-9_]{1,64}$/', $value) === 1 ? $value : 'other';
	}

	public static function isKnown(string $code): bool {
		return isset(self::LABELS[$code]);
	}

	/** English label; a sport that is not listed reads as its code, with spaces. */
	public static function label(string $code): string {
		return self::LABELS[$code] ?? ucfirst(str_replace('_', ' ', $code));
	}
}
