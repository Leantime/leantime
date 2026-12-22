The .woff2 files in this folder are made from the .ttf files next to them.
WOFF2 is lossless compression: glyphs, metrics and hinting are the same as the .ttf.
They were made with fontTools (python3 -m pip install fonttools brotli):

    python3 -c "from fontTools.ttLib import woff2; woff2.compress('Roboto-Regular.ttf', 'Roboto-Regular.woff2')"

The fonts are under the Apache License 2.0 (LICENSE.txt).
