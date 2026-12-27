# Icons

The four NELSIS glyphs that extend the Lucide set. Each is a 24px stroke icon (1.75 stroke, round caps and joins) drawn to Lucide's grid so it sits beside Lucide icons without adjustment.

- `nelsis-gpu.svg`: GPU server (registry name `gpu`).
- `nelsis-vds.svg`: virtual dedicated server (`vds`).
- `nelsis-dedicated.svg`: dedicated server (`dedicated`).
- `nelsis-cloud-node.svg`: managed cloud / region node (`cloud`).

These files are inked in `plum-500` (#7a5492) so they read on light and dark pages here. In code they use `currentColor` and take the text colour; render them through `<Icon name="gpu" />`, never as image files.
