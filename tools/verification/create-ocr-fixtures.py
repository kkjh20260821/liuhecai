"""Generate deterministic printed Chinese OCR inputs, not synthetic OCR results."""
from pathlib import Path
from PIL import Image, ImageDraw, ImageFont

root = Path(__file__).resolve().parents[2]
font = ImageFont.truetype('C:/Windows/Fonts/msyh.ttc', 56)
for filename, text in [('ocr-print-fixture.png', '特码 08 各 10'), ('ocr-unclassified-fixture.png', '这是图片核对说明')]:
    image = Image.new('RGB', (900, 220), 'white')
    ImageDraw.Draw(image).text((45, 65), text, fill='black', font=font)
    image.save(root / 'docs/verification' / filename)
    print(filename)
image = Image.new('RGB', (1400, 320), 'white')
ImageDraw.Draw(image).multiline_text((45, 40), '特码 08 09 各 10\n平码 10 各 2', fill='black', font=font, spacing=26)
image.save(root / 'docs/verification/ocr-multiline-fixture.png')
print('ocr-multiline-fixture.png')
