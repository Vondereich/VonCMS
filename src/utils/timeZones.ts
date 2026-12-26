/** Time zones offered in General Settings. Every name is known to both PHP and browsers. */
const TIME_ZONES = [
  'UTC',
  'Africa/Algiers',
  'Africa/Cairo',
  'Africa/Casablanca',
  'Africa/Johannesburg',
  'Africa/Lagos',
  'Africa/Nairobi',
  'America/Anchorage',
  'America/Argentina/Buenos_Aires',
  'America/Bogota',
  'America/Caracas',
  'America/Chicago',
  'America/Denver',
  'America/Halifax',
  'America/Lima',
  'America/Los_Angeles',
  'America/Mexico_City',
  'America/New_York',
  'America/Phoenix',
  'America/Santiago',
  'America/Sao_Paulo',
  'America/St_Johns',
  'America/Toronto',
  'Asia/Almaty',
  'Asia/Baghdad',
  'Asia/Bangkok',
  'Asia/Brunei',
  'Asia/Colombo',
  'Asia/Dhaka',
  'Asia/Dubai',
  'Asia/Ho_Chi_Minh',
  'Asia/Hong_Kong',
  'Asia/Jakarta',
  'Asia/Jayapura',
  'Asia/Jerusalem',
  'Asia/Kabul',
  'Asia/Karachi',
  'Asia/Kathmandu',
  'Asia/Kolkata',
  'Asia/Kuala_Lumpur',
  'Asia/Kuching',
  'Asia/Makassar',
  'Asia/Manila',
  'Asia/Novosibirsk',
  'Asia/Riyadh',
  'Asia/Seoul',
  'Asia/Shanghai',
  'Asia/Singapore',
  'Asia/Taipei',
  'Asia/Tashkent',
  'Asia/Tehran',
  'Asia/Tokyo',
  'Asia/Vladivostok',
  'Asia/Yangon',
  'Asia/Yekaterinburg',
  'Atlantic/Reykjavik',
  'Australia/Adelaide',
  'Australia/Brisbane',
  'Australia/Darwin',
  'Australia/Perth',
  'Australia/Sydney',
  'Europe/Amsterdam',
  'Europe/Athens',
  'Europe/Berlin',
  'Europe/Bucharest',
  'Europe/Dublin',
  'Europe/Helsinki',
  'Europe/Istanbul',
  'Europe/Kyiv',
  'Europe/Lisbon',
  'Europe/London',
  'Europe/Madrid',
  'Europe/Moscow',
  'Europe/Paris',
  'Europe/Rome',
  'Europe/Stockholm',
  'Europe/Warsaw',
  'Pacific/Auckland',
  'Pacific/Fiji',
  'Pacific/Guam',
  'Pacific/Honolulu',
  'Pacific/Port_Moresby',
];

const YEAR = new Date().getUTCFullYear();
const labels = new Map<string, string>();

/** For example "GMT+8", or "GMT-5/-4" where clocks change during the year. */
const describeTimeZone = (zone: string): string => {
  const cached = labels.get(zone);
  if (cached) return cached;
  let label = zone;
  try {
    const format = new Intl.DateTimeFormat('en-US', {
      timeZone: zone,
      timeZoneName: 'shortOffset',
    });
    const offsets = [0, 6].map((month) => {
      const part = format
        .formatToParts(new Date(Date.UTC(YEAR, month, 1)))
        .find(({ type }) => type === 'timeZoneName');
      return part?.value.replace('GMT', '') || '+0';
    });
    const minutes = (offset: string) => {
      const [hours, extra = '0'] = offset.slice(1).split(':');
      return (Number(hours) * 60 + Number(extra)) * (offset[0] === '-' ? -1 : 1);
    };
    const distinct = [...new Set(offsets)].sort((a, b) => minutes(a) - minutes(b));
    label = `${zone} (GMT${distinct.join('/')})`;
  } catch {
    // An older browser without this zone still lists its name.
  }
  labels.set(zone, label);
  return label;
};

/** The offered zones, plus the saved one when it came from somewhere else. */
export const getTimeZoneOptions = (current?: string): { value: string; label: string }[] =>
  (current && !TIME_ZONES.includes(current) ? [current, ...TIME_ZONES] : TIME_ZONES).map(
    (value) => ({ value, label: describeTimeZone(value) })
  );
