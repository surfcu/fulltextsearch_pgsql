#!/usr/bin/env python3
"""Regenerates the DXF test fixtures. Needs ezdxf (pip install ezdxf).

    python3 tests/fixtures/make-dxf-fixtures.py

plan-r2018.dxf  AutoCAD 2018 (AC1032): strings are UTF-8.
plan-r12.dxf    AutoCAD R12 (AC1009) with $DWGCODEPAGE ANSI_1254: strings are Windows-1254,
                characters outside it written as \\U+XXXX escapes.
"""

from pathlib import Path

import ezdxf
from ezdxf.math import Vec2
from ezdxf.enums import TextEntityAlignment

HERE = Path(__file__).resolve().parent


def common(doc):
    msp = doc.modelspace()
    doc.layers.add('A-DUVAR-BETONARME')
    doc.layers.add('A-MOBİLYA')
    msp.add_text('ZEMİN KAT PLANI', dxfattribs={'layer': 'A-DUVAR-BETONARME', 'height': 5}).set_placement(
        (0, 0), align=TextEntityAlignment.LEFT)
    # Special characters: diameter, degree, plus-minus; underline toggles.
    msp.add_text('%%c12 donatı %%uaçıklık%%u 90%%d %%p5 mm', dxfattribs={'height': 2.5})
    return msp


def r2018():
    doc = ezdxf.new('R2018', setup=True)
    msp = common(doc)

    # MTEXT longer than 250 characters is split into group 3 chunks followed by group 1.
    long_note = 'Yangın merdiveni yönetmeliğe uygun olarak tasarlanmıştır. ' * 6
    msp.add_mtext(
        '{\\fArial|b1|i0|c162|p34;\\H2.5x;GENEL NOTLAR}\\P'
        '1. Tüm ölçüler \\Lsantimetredir\\l.\\P'
        '2. Beton sınıfı \\C1;C30/37\\C256;, çelik \\S8^10;.\\P'
        '3. Islak hacimlerde su yalıtımı yapılacaktır\\~\\{önemli\\}.\\P'
        + long_note,
        dxfattribs={'char_height': 2.5},
    )

    # A title block: a block with attribute definitions, inserted with values.
    block = doc.blocks.new('ANTET')
    block.add_text('PROJE', dxfattribs={'height': 2})
    block.add_attdef('PROJE_ADI', (0, -5), dxfattribs={'height': 2, 'prompt': 'Proje adı?'})
    block.add_attdef('PAFTA_NO', (0, -10), dxfattribs={'height': 2, 'prompt': 'Pafta no?'})
    insert = msp.add_blockref('ANTET', (100, 0))
    insert.add_auto_attribs({'PROJE_ADI': 'Kırklareli Konutları', 'PAFTA_NO': 'A-101'})
    # The same room tag many times: kept once.
    for x in range(20):
        msp.add_text('SALON', dxfattribs={'height': 2}).set_placement((x * 10, 50))

    dim = msp.add_linear_dim(base=(0, 20), p1=(0, 0), p2=(450, 0), text='<> aks arası')
    dim.render()
    msp.add_linear_dim(base=(0, 30), p1=(0, 0), p2=(300, 0)).render()

    ml = msp.add_multileader_mtext('Standard')
    ml.set_content('Asma tavan \\Pkotu +2.80', char_height=2.5)
    ml.add_leader_line(ezdxf.render.mleader.ConnectionSide.left, [Vec2(10, 10)])
    ml.build(insert=Vec2(20, 20))

    doc.layouts.new('PAFTA-01 VAZİYET')
    doc.saveas(HERE / 'plan-r2018.dxf')


def r12():
    doc = ezdxf.new('R12')
    doc.encoding = 'cp1254'  # also sets $DWGCODEPAGE to ANSI_1254
    msp = common(doc)
    msp.add_text('Çatı arası ısı yalıtımı Ω', dxfattribs={'height': 2.5})
    doc.saveas(HERE / 'plan-r12.dxf')


if __name__ == '__main__':
    r2018()
    r12()
