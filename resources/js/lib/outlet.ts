/** The design shows the outlet as a brand ("The Maple") over a tagline ("Board Game Cafe"); a name without that tagline is all brand. */
export function outletBrand(name: string): { brand: string; tagline: string | null } {
    const m = /^(.+?)\s+(Board Game Cafe)$/i.exec(name.trim());

    return m ? { brand: m[1], tagline: m[2] } : { brand: name, tagline: null };
}
