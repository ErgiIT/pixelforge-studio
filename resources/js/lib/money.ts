// Money arrives from the server as nanodollar strings ($1 = 1,000,000,000).
// We use BigInt (exact integers), never JavaScript numbers (floats).

export interface Money {
    nano: string;
    formatted: string;
    exact: string;
}

const NANO_PER_DOLLAR = 1_000_000_000n;

/** Same rules as PHP Nanodollars::format: 2 to 9 decimals, trailing zeros trimmed. */
export function formatNano(nano: bigint): string {
    const sign = nano < 0n ? '-' : '';
    const abs = nano < 0n ? -nano : nano;
    const whole = abs / NANO_PER_DOLLAR;
    const fraction = (abs % NANO_PER_DOLLAR).toString().padStart(9, '0').replace(/0+$/, '').padEnd(2, '0');

    return `${sign}$${whole}.${fraction}`;
}

/** "$0.046125000": all 9 decimals, for tooltips. */
export function exactNano(nano: bigint): string {
    const sign = nano < 0n ? '-' : '';
    const abs = nano < 0n ? -nano : nano;

    return `${sign}$${abs / NANO_PER_DOLLAR}.${(abs % NANO_PER_DOLLAR).toString().padStart(9, '0')}`;
}
