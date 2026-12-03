import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const packageRoot = path.resolve(__dirname, '..');
const repoRoot = path.resolve(packageRoot, '../..');

const phpEnumsDir = path.join(repoRoot, 'apps/api/app/Domain/Shared/Enums');
const tsEnumsPath = path.join(packageRoot, 'src/enums.ts');

const EXPECTED_CONST_MAP = new Map([
  ['ProvenanceLabel', 'PROVENANCE_LABELS'],
  ['LevelPembelanjaan', 'LEVEL_PEMBELANJAAN'],
  ['JenisKegiatan', 'JENIS_KEGIATAN'],
  ['JenisPaket', 'JENIS_PAKET'],
  ['MetodePengadaan', 'METODE_PENGADAAN'],
  ['StatusPaket', 'STATUS_PAKET'],
  ['PresisiLokasi', 'PRESISI_LOKASI'],
  ['StatusAksesDokumen', 'STATUS_AKSES_DOKUMEN'],
  ['JenisTemuan', 'JENIS_TEMUAN'],
  ['TingkatTemuan', 'TINGKAT_TEMUAN'],
  ['StatusSumberPipeline', 'STATUS_SUMBER_PIPELINE'],
  ['StatusModerasi', 'STATUS_MODERASI'],
  ['StatusPpid', 'STATUS_PPID'],
]);

function parsePhpEnums(dirPath) {
  const files = fs
    .readdirSync(dirPath)
    .filter((file) => file.endsWith('.php'))
    .sort();

  const parsed = new Map();

  for (const file of files) {
    const content = fs.readFileSync(path.join(dirPath, file), 'utf8');
    const enumMatch = content.match(/enum\s+([A-Za-z0-9_]+)\s*:\s*string/);
    if (!enumMatch) {
      throw new Error(`Unable to parse string-backed PHP enum declaration in ${file}`);
    }

    const enumName = enumMatch[1];
    const values = [];
    const caseRegex = /case\s+[A-Za-z0-9_]+\s*=\s*'([^']+)'\s*;/g;
    let match;
    while ((match = caseRegex.exec(content)) !== null) {
      values.push(match[1]);
    }

    if (values.length === 0) {
      throw new Error(`No enum cases parsed in ${file}`);
    }

    parsed.set(enumName, values);
  }

  return parsed;
}

function parseTsEnums(filePath) {
  const content = fs.readFileSync(filePath, 'utf8');

  const constMap = new Map();
  const constRegex = /export const ([A-Z0-9_]+)\s*=\s*\[([\s\S]*?)\]\s*as const;/g;
  let match;
  while ((match = constRegex.exec(content)) !== null) {
    const constName = match[1];
    const body = match[2];
    const values = [];
    const itemRegex = /'([^']+)'/g;
    let itemMatch;
    while ((itemMatch = itemRegex.exec(body)) !== null) {
      values.push(itemMatch[1]);
    }
    constMap.set(constName, values);
  }

  const typeMap = new Map();
  const typeRegex = /export type ([A-Za-z0-9_]+)\s*=\s*\(typeof ([A-Z0-9_]+)\)\[number\];/g;
  while ((match = typeRegex.exec(content)) !== null) {
    typeMap.set(match[1], match[2]);
  }

  return { constMap, typeMap };
}

function arraysEqual(a, b) {
  if (a.length !== b.length) {
    return false;
  }
  return a.every((val, index) => val === b[index]);
}

function stripComments(source) {
  return source.replace(
    /\/\*[\s\S]*?\*\/|\/\/[^\r\n]*|'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"|`(?:\\.|[^`\\])*`/g,
    (match) => (match.startsWith('/*') || match.startsWith('//') ? ' ' : match)
  );
}

function main() {
  const phpEnums = parsePhpEnums(phpEnumsDir);
  const { constMap, typeMap } = parseTsEnums(tsEnumsPath);

  const errors = [];

  if (phpEnums.size !== EXPECTED_CONST_MAP.size) {
    errors.push(`Expected ${EXPECTED_CONST_MAP.size} PHP enums in ${phpEnumsDir}, found ${phpEnums.size}`);
  }

  if (constMap.size !== EXPECTED_CONST_MAP.size) {
    errors.push(`Expected ${EXPECTED_CONST_MAP.size} const arrays in ${tsEnumsPath}, found ${constMap.size}`);
  }

  if (typeMap.size !== EXPECTED_CONST_MAP.size) {
    errors.push(`Expected ${EXPECTED_CONST_MAP.size} union types in ${tsEnumsPath}, found ${typeMap.size}`);
  }

  for (const [enumName, phpValues] of phpEnums.entries()) {
    const expectedConstName = EXPECTED_CONST_MAP.get(enumName);
    if (!expectedConstName) {
      errors.push(`Unexpected PHP enum not in parity mapping: ${enumName}`);
      continue;
    }

    const tsConstValues = constMap.get(expectedConstName);
    if (!tsConstValues) {
      errors.push(`Missing TypeScript const ${expectedConstName} for PHP enum ${enumName}`);
      continue;
    }

    const referencedConst = typeMap.get(enumName);
    if (referencedConst !== expectedConstName) {
      errors.push(
        `Missing or mismatched TypeScript type ${enumName}: expected (typeof ${expectedConstName})[number], got ${referencedConst ?? 'missing'}`
      );
    }

    if (!arraysEqual(phpValues, tsConstValues)) {
      errors.push(
        `Value mismatch for ${enumName} (${expectedConstName}): PHP=[${phpValues.join(', ')}] vs TS=[${tsConstValues.join(', ')}]`
      );
    } else {
      console.log(`[OK] ${enumName} <-> ${expectedConstName} (${phpValues.length} values)`);
    }
  }

  const tsSrcFiles = fs
    .readdirSync(path.join(packageRoot, 'src'))
    .filter((file) => file.endsWith('.ts'));

  for (const file of tsSrcFiles) {
    const srcContent = fs.readFileSync(path.join(packageRoot, 'src', file), 'utf8');
    const commentFreeContent = stripComments(srcContent);
    if (/\bany\b/.test(commentFreeContent)) {
      errors.push(`Prohibited 'any' token detected in src/${file}`);
    }
  }

  if (errors.length > 0) {
    for (const err of errors) {
      console.error(`[FAIL] ${err}`);
    }
    process.exit(1);
  }

  console.log(`[OK] All ${phpEnums.size} PHP domain enums match packages/shared-types/src/enums.ts 1:1 with zero 'any'.`);
}

main();
