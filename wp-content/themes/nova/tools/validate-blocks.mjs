import { readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const blockName = '[a-z][a-z0-9_-]*(?:/[a-z][a-z0-9_-]*)?';
const opening = new RegExp('^wp:(' + blockName + ')(?:\\s+([\\s\\S]+))?$');
const closing = new RegExp('^/wp:(' + blockName + ')$');

export function validateBlocks(source) {
  const stack = [];
  const errors = [];
  const markers = /<!--\s*(\/?wp:[\s\S]*?)(?:-->|$)/g;

  for (const marker of source.matchAll(markers)) {
    const line = source.slice(0, marker.index).split('\n').length;

    if (!marker[0].endsWith('-->') || marker[1].includes('<!--')) {
      errors.push('line ' + line + ': unterminated block comment');
      continue;
    }

    const body = marker[1].trim();
    const end = body.match(closing);

    if (end) {
      const previous = stack.pop();

      if (previous?.name !== end[1]) {
        const expected = previous ? 'expected /wp:' + previous.name + ' from line ' + previous.line : 'no open block';
        errors.push('line ' + line + ': unexpected /wp:' + end[1] + ' (' + expected + ')');
      }

      continue;
    }

    const selfClosing = body.endsWith('/');
    const start = (selfClosing ? body.slice(0, -1).trimEnd() : body).match(opening);

    if (!start) {
      errors.push('line ' + line + ': malformed block comment');
      continue;
    }

    const [, name, attributes] = start;

    if (attributes !== undefined) {
      try {
        const parsed = JSON.parse(attributes);

        if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) {
          throw new Error('attributes must be a JSON object');
        }
      } catch (error) {
        errors.push('line ' + line + ': invalid attributes for wp:' + name + ' (' + error.message + ')');
      }
    }

    if (!selfClosing) {
      stack.push({ name, line });
    }
  }

  for (const { name, line } of stack) {
    errors.push('line ' + line + ': unclosed wp:' + name);
  }

  return errors;
}

if (fileURLToPath(import.meta.url) === resolve(process.argv[1] ?? '')) {
  const root = fileURLToPath(new URL('../', import.meta.url));
  let total = 0;

  for (const [directory, extension] of [['templates', '.html'], ['parts', '.html'], ['patterns', '.php']]) {
    const files = readdirSync(join(root, directory)).filter((name) => name.endsWith(extension)).sort();

    for (const name of files) {
      const file = directory + '/' + name;
      const source = readFileSync(join(root, file), 'utf8');
      const markup = extension === '.php'
        ? source.replace(/<\?php\b[\s\S]*?\?>/g, (code) => code.replace(/[^\r\n]/g, ''))
        : source;
      const errors = validateBlocks(markup);

      for (const error of errors) {
        console.error(file + ': ' + error);
        process.exitCode = 1;
      }
    }

    total += files.length;
  }

  if (!process.exitCode) {
    console.log('Validated block comments and JSON attributes in ' + total + ' files.');
  }
}
