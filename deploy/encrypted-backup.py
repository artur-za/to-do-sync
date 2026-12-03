#!/usr/bin/env python3
"""Snapshot live SQLite and encrypt it to an offline age recipient."""
import argparse
import hashlib
import os
from pathlib import Path
import sqlite3
import subprocess
import tempfile

def backup(database, output, recipients, age):
    database = database.resolve(strict=True)
    if output.exists():
        raise FileExistsError('Choose a new backup name')
    output.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(dir=output.parent) as temp:
        snapshot = Path(temp) / 'snapshot.sqlite'
        source = sqlite3.connect(database.as_uri() + '?mode=ro', uri=True)
        target = sqlite3.connect(snapshot)
        try:
            source.backup(target, pages=128)
            if target.execute('PRAGMA quick_check').fetchall() != [('ok',)]:
                raise RuntimeError('SQLite snapshot failed integrity check')
        finally:
            target.close()
            source.close()
        digest = hashlib.sha256()
        with snapshot.open('rb') as data:
            for chunk in iter(lambda: data.read(1048576), b''):
                digest.update(chunk)
        ciphertext = Path(temp) / 'snapshot.age'
        subprocess.run([age, '-R', str(recipients), '-o', str(ciphertext), str(snapshot)], check=True)
        os.chmod(ciphertext, 0o600)
        os.link(ciphertext, output)  # Atomic publication without replacing an earlier backup.
        return digest.hexdigest()

if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--database', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--recipients', type=Path, required=True)
    parser.add_argument('--age', default='age')
    args = parser.parse_args()
    os.umask(0o077)
    print(backup(args.database, args.output, args.recipients, args.age))
