import * as readline from 'node:readline/promises';
import { Writable } from 'node:stream';

export async function readStdin(): Promise<string> {
  const chunks: Buffer[] = [];
  for await (const chunk of process.stdin) chunks.push(chunk as Buffer);
  return Buffer.concat(chunks).toString('utf8').trim();
}

/** Prompts without echoing what is typed. */
export async function promptHidden(question: string): Promise<string> {
  let muted = false;
  const out = new Writable({
    write(chunk, _enc, cb) {
      if (!muted) process.stdout.write(chunk);
      cb();
    },
  });
  const rl = readline.createInterface({ input: process.stdin, output: out, terminal: true });
  const pending = rl.question(question);
  muted = true;
  const answer = await pending;
  rl.close();
  process.stdout.write('\n');
  return answer.trim();
}
