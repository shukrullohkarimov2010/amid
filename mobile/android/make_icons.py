"""Значки приложения из icon-source.png: белая буква на зелёном фоне.

Картинка-источник маленькая (225 px), поэтому буква вырезается по яркости, увеличивается и обводится заново:
края остаются чёткими на любом экране. Фон и тень строятся по цветам источника.

Запуск из этой папки: python -I make_icons.py
"""

import os

from PIL import Image, ImageDraw, ImageFilter

HERE = os.path.dirname(os.path.abspath(__file__))
RES = os.path.join(HERE, 'res')
DENSITIES = {'mdpi': 1, 'hdpi': 1.5, 'xhdpi': 2, 'xxhdpi': 3, 'xxxhdpi': 4}
TOP = (71, 199, 112)
BOTTOM = (38, 162, 76)
MASTER = 1800  # сторона квадрата источника после увеличения


def traced(source):
    """Маска буквы и оттенок её белого по высоте."""
    width, height = source.size
    red = source.split()[0]
    greys = []

    for y in range(height):
        whites = sorted(value for value in (red.getpixel((x, y)) for x in range(width)) if value > 200)
        greys.append(whites[len(whites) // 2] if whites else None)

    known = [y for y, grey in enumerate(greys) if grey is not None]
    greys = [greys[min(known, key=lambda row: abs(row - y))] for y in range(height)]
    greys = [round(sum(greys[max(0, y - 4):y + 5]) / len(greys[max(0, y - 4):y + 5])) for y in range(height)]

    matte = Image.new('L', source.size, 0)

    for y in range(height):
        background = red.getpixel((5, y))

        for x in range(width):
            alpha = (red.getpixel((x, y)) - background) / (greys[y] - background)
            matte.putpixel((x, y), round(255 * min(1, max(0, alpha))))

    # Размытие перед обводкой убирает «лесенку» крупных пикселей источника.
    smooth = matte.resize((MASTER, MASTER), Image.BICUBIC).filter(ImageFilter.GaussianBlur(MASTER / 225 * 0.8))
    mask = smooth.point(lambda v: max(0, min(255, (v - 128) * 9 + 128)))
    column = Image.new('L', (1, height))
    column.putdata(greys)

    return mask, column.resize((MASTER, MASTER), Image.BILINEAR)


def with_shadow(mask, shade):
    """Буква с мягкой тенью под ней на прозрачном фоне."""
    step = MASTER / 225
    cast = Image.new('L', mask.size, 0)
    cast.paste(mask, (0, round(1.5 * step)))
    art = Image.new('RGBA', mask.size, (0, 50, 15, 0))
    art.putalpha(cast.filter(ImageFilter.GaussianBlur(2 * step)).point(lambda v: round(v * 0.3)))
    art.alpha_composite(Image.merge('RGBA', (shade, shade, shade, mask)))

    return art


def gradient(size):
    column = Image.new('RGB', (1, size))
    column.putdata([tuple(round(a + (b - a) * y / (size - 1)) for a, b in zip(TOP, BOTTOM)) for y in range(size)])

    return column.resize((size, size))


def square(art, size):
    """Значок целиком: фон и буква."""
    image = gradient(size).convert('RGBA')
    image.alpha_composite(art.resize((size, size), Image.LANCZOS))

    return image


def layer(art, canvas, visible):
    """Слой адаптивного значка: видимая часть занимает 72 dp из 108 dp."""
    image = Image.new('RGBA', (canvas, canvas), (0, 0, 0, 0))
    offset = (canvas - visible) // 2
    image.alpha_composite(art.resize((visible, visible), Image.LANCZOS), (offset, offset))

    return image


def rounded(image, radius):
    big = Image.new('L', (image.width * 4, image.height * 4), 0)
    ImageDraw.Draw(big).rounded_rectangle((0, 0, big.width - 1, big.height - 1), radius * 4, fill=255)
    out = image.copy()
    out.putalpha(big.resize(image.size, Image.LANCZOS))
    return out


def hex_colour(colour):
    return '#' + ''.join(f'{min(255, max(0, round(channel))):02X}' for channel in colour)


def write(folder, name, text):
    os.makedirs(os.path.join(RES, folder), exist_ok=True)

    with open(os.path.join(RES, folder, name), 'w', encoding='utf-8', newline='\n') as handle:
        handle.write('<?xml version="1.0" encoding="utf-8"?>\n' + text)


def main():
    mask, shade = traced(Image.open(os.path.join(HERE, 'icon-source.png')).convert('RGB'))
    art = with_shadow(mask, shade)
    silhouette = Image.new('RGBA', mask.size, (0, 0, 0, 0))
    silhouette.putalpha(mask)

    for name, scale in DENSITIES.items():
        folder = os.path.join(RES, f'mipmap-{name}')
        os.makedirs(folder, exist_ok=True)
        canvas, visible, legacy = round(108 * scale), round(72 * scale), round(48 * scale)
        layer(art, canvas, visible).save(os.path.join(folder, 'ic_launcher_foreground.png'))
        layer(silhouette, canvas, visible).save(os.path.join(folder, 'ic_launcher_monochrome.png'))
        rounded(square(art, legacy), legacy * 0.2).save(os.path.join(folder, 'ic_launcher.png'))
        rounded(square(art, legacy), legacy / 2).save(os.path.join(folder, 'ic_launcher_round.png'))

    square(art, 512).convert('RGB').save(os.path.join(HERE, 'play-store-512.png'))

    # Фон адаптивного значка шире видимой части на четверть с каждой стороны: цвета продлены на столько же.
    overhang = [(b - a) / 4 for a, b in zip(TOP, BOTTOM)]
    write('drawable', 'ic_launcher_background.xml',
          '<shape xmlns:android="http://schemas.android.com/apk/res/android">\n'
          '    <gradient\n'
          '        android:angle="270"\n'
          f'        android:startColor="{hex_colour(a - d for a, d in zip(TOP, overhang))}"\n'
          f'        android:endColor="{hex_colour(b + d for b, d in zip(BOTTOM, overhang))}" />\n'
          '</shape>\n')

    for name in ('ic_launcher.xml', 'ic_launcher_round.xml'):
        write('mipmap-anydpi-v26', name,
              '<adaptive-icon xmlns:android="http://schemas.android.com/apk/res/android">\n'
              '    <background android:drawable="@drawable/ic_launcher_background" />\n'
              '    <foreground android:drawable="@mipmap/ic_launcher_foreground" />\n'
              '    <monochrome android:drawable="@mipmap/ic_launcher_monochrome" />\n'
              '</adaptive-icon>\n')


if __name__ == '__main__':
    main()
