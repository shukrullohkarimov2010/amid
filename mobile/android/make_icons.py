"""Значки приложения из icon-source.png: белая буква и метка «AI» на зелёном фоне.

Из картинки берутся буква (по яркости) и метка (по её форме), а фон и тень строятся заново по цветам источника:
Android сам обрезает значок по форме телефона, и готовый скруглённый квадрат с картинки для этого не годится.

Запуск из этой папки: python -I make_icons.py
"""

import math
import os

from PIL import Image, ImageChops, ImageDraw, ImageFilter

HERE = os.path.dirname(os.path.abspath(__file__))
RES = os.path.join(HERE, 'res')
DENSITIES = {'mdpi': 1, 'hdpi': 1.5, 'xhdpi': 2, 'xxhdpi': 3, 'xxxhdpi': 4}
TOP = (68, 203, 113)
BOTTOM = (32, 164, 77)
# Рисунок чуть уменьшен, чтобы метка в углу не срезалась на телефонах с круглыми значками.
FIT = 0.95


def bright(image, level):
    """Маска почти белых точек: все три канала выше порога."""
    red, green, blue = image.split()

    return ImageChops.darker(ImageChops.darker(red, green), blue).point(lambda v: 255 if v > level else 0)


def inside(size, box):
    """Внутренность зелёного квадрата без краёв: его светлые уголки снаружи — тоже «почти белые»."""
    centre_x, centre_y = (box[0] + box[2]) / 2, (box[1] + box[3]) / 2
    half_x, half_y = (box[2] - box[0]) / 2 - 12, (box[3] - box[1]) / 2 - 12
    points = []

    for step in range(720):
        angle = math.radians(step / 2)
        c, s = math.cos(angle), math.sin(angle)
        points.append((centre_x + math.copysign(abs(c) ** (2 / 4.4), c) * half_x, centre_y + math.copysign(abs(s) ** (2 / 4.4), s) * half_y))

    mask = Image.new('L', size, 0)
    ImageDraw.Draw(mask).polygon(points, fill=255)

    return mask


def stadium(size, box):
    """Маска метки: прямоугольник с полностью скруглёнными концами, края сглажены."""
    big = Image.new('L', (size[0] * 4, size[1] * 4), 0)
    scaled = [edge * 4 for edge in box]
    ImageDraw.Draw(big).rounded_rectangle(scaled, (scaled[3] - scaled[1]) / 2, fill=255)

    return big.resize(size, Image.LANCZOS)


def parts(source):
    """Буква, метка и силуэт для тематических значков в координатах зелёного квадрата источника."""
    red, green, _ = source.split()
    square_box = ImageChops.subtract(green, red).point(lambda v: 255 if v > 60 else 0).getbbox()
    left, top, right, bottom = square_box
    width, height = right - left, bottom - top

    white = ImageChops.darker(bright(source, 180), inside(source.size, square_box))
    corner = (left + int(width * 0.68), top, right, top + int(height * 0.3))
    found = white.crop(corner).getbbox()
    badge_box = (corner[0] + found[0], corner[1] + found[1], corner[0] + found[2] - 1, corner[1] + found[3] - 1)
    badge_mask = stadium(source.size, badge_box)

    rest = white.copy()
    ImageDraw.Draw(rest).rectangle((badge_box[0] - 8, badge_box[1] - 8, badge_box[2] + 8, badge_box[3] + 8), fill=0)
    letter_left, letter_top, letter_right, letter_bottom = rest.crop(square_box).getbbox()
    letter_box = (left + letter_left - 6, top + letter_top - 6, left + letter_right + 6, top + letter_bottom + 6)

    pixels = red.load()
    matte = Image.new('L', source.size, 0)
    shade = Image.new('L', source.size, 250)
    out, paint = matte.load(), ImageDraw.Draw(shade)
    grey = 250

    for y in range(letter_box[1], letter_box[3]):
        background = pixels[left + 60, y]
        whites = sorted(pixels[x, y] for x in range(letter_box[0], letter_box[2]) if pixels[x, y] > 200)
        grey = whites[len(whites) // 2] if whites else grey
        paint.line((0, y, source.width, y), fill=grey)

        for x in range(letter_box[0], letter_box[2]):
            out[x, y] = round(255 * min(1, max(0, (pixels[x, y] - background) / (grey - background))))

    shade.paste(grey, (0, letter_box[3], source.width, source.height))
    letter_mask = matte.point(lambda v: max(0, min(255, round((v - 128) * 1.6 + 128))))

    # В силуэте надпись «AI» вырезана из метки: одноцветный значок иначе показал бы сплошную таблетку.
    text = red.point(lambda v: max(0, min(255, round((255 - v) * 255 / 215))))
    silhouette = ImageChops.lighter(letter_mask, ImageChops.multiply(badge_mask, ImageChops.invert(text)))

    badge = source.convert('RGBA')
    badge.putalpha(badge_mask)

    return square_box, letter_mask, shade, badge, silhouette


def framed(layer, square_box):
    """Квадрат зелёного поля из слоя в координатах источника, рисунок уменьшен до FIT вокруг центра."""
    side = max(square_box[2] - square_box[0], square_box[3] - square_box[1])
    cut = layer.crop(square_box).resize((round(side * FIT), round(side * FIT)), Image.LANCZOS)
    image = Image.new('RGBA', (side, side), (0, 0, 0, 0))
    offset = (side - cut.width) // 2
    image.paste(cut, (offset, offset))

    return image


def artwork(source):
    """Буква с мягкой тенью и метка на прозрачном фоне, и силуэт."""
    square_box, letter_mask, shade, badge, silhouette = parts(source)
    letter = Image.merge('RGBA', (shade, shade, shade, letter_mask))
    letter = framed(letter, square_box)
    side = letter.width

    cast = Image.new('L', letter.size, 0)
    cast.paste(letter.getchannel('A'), (0, round(side * 0.007)))
    art = Image.new('RGBA', letter.size, (0, 60, 25, 0))
    art.putalpha(cast.filter(ImageFilter.GaussianBlur(side * 0.011)).point(lambda v: round(v * 0.28)))
    art.alpha_composite(letter)
    art.alpha_composite(framed(badge, square_box))

    flat = Image.new('RGBA', source.size, (255, 255, 255, 0))
    flat.putalpha(silhouette)

    return art, framed(flat, square_box)


def gradient(size):
    column = Image.new('RGB', (1, size))
    column.putdata([tuple(round(a + (b - a) * y / (size - 1)) for a, b in zip(TOP, BOTTOM)) for y in range(size)])

    return column.resize((size, size))


def square(art, size):
    """Значок целиком: фон и рисунок."""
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
    ImageDraw.Draw(big).rounded_rectangle((0, 0, big.width - 1, big.height - 1), math.floor(radius * 4), fill=255)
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
    art, silhouette = artwork(Image.open(os.path.join(HERE, 'icon-source.png')).convert('RGB'))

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
