"""Check actual package validation and the lifecycle path regression."""
import argparse
from pathlib import Path
import sys
import tempfile
import zipfile

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import build


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--package', type=Path, required=True)
    args = parser.parse_args()
    build.validate(args.package)
    print('PASS release package has valid SDK lifecycle executable paths')
    with tempfile.TemporaryDirectory(prefix='dub-bad-manifest-') as td:
        bad = Path(td) / 'bad.zip'
        with zipfile.ZipFile(args.package) as original, zipfile.ZipFile(bad, 'w') as target:
            for item in original.infolist():
                data = original.read(item.filename)
                if item.filename == 'dune_plugin.xml':
                    data = data.replace(b'<run_string>bin/service.sh', b'<run_string>sh bin/service.sh')
                target.writestr(item, data)
        try:
            build.validate(bad)
        except AssertionError as exc:
            assert 'packaged executable' in str(exc), 'Rejected for an unrelated reason'
        else:
            raise AssertionError('Invalid interpreter prefix was accepted')
    print('PASS package validator rejects the extra sh prefix that breaks SDK global actions')
    print('TOTAL 2 packaging checks passed')


if __name__ == '__main__':
    main()
