export function maskPhone(value: string): string {
    const d = value.replace(/\D/g, '').slice(0, 11);

    if (d.length === 0) {
return '';
}

    if (d.length <= 2) {
return `(${d}`;
}

    if (d.length <= 6) {
return `(${d.slice(0, 2)}) ${d.slice(2)}`;
}

    if (d.length <= 10) {
return `(${d.slice(0, 2)}) ${d.slice(2, 6)}-${d.slice(6)}`;
}

    return `(${d.slice(0, 2)}) ${d.slice(2, 7)}-${d.slice(7)}`;
}

export function maskCpf(value: string): string {
    return value
        .replace(/\D/g, '')
        .slice(0, 11)
        .replace(/(\d{3})(\d)/, '$1.$2')
        .replace(/(\d{3})(\d)/, '$1.$2')
        .replace(/(\d{3})(\d{1,2})$/, '$1-$2');
}

/** CNPJ: 00.000.000/0000-00. */
export function maskCnpj(value: string): string {
    return value
        .replace(/\D/g, '')
        .slice(0, 14)
        .replace(/^(\d{2})(\d)/, '$1.$2')
        .replace(/^(\d{2})\.(\d{3})(\d)/, '$1.$2.$3')
        .replace(/\.(\d{3})(\d)/, '.$1/$2')
        .replace(/(\d{4})(\d)/, '$1-$2');
}

/** CPF até 11 dígitos, CNPJ a partir do 12º: a máscara acompanha o que a pessoa digita. */
export function maskCpfCnpj(value: string): string {
    const digits = value.replace(/\D/g, '');

    return digits.length > 11 ? maskCnpj(digits) : maskCpf(digits);
}

/** CEP: 00000-000. */
export function maskCep(value: string): string {
    return value
        .replace(/\D/g, '')
        .slice(0, 8)
        .replace(/^(\d{5})(\d)/, '$1-$2');
}
