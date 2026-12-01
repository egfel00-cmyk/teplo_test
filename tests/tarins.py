# 205-я: вставити/замінити поле в water-блоці запису справочника, не ламаючи змішане форматування prov_*.json.
# from tarins import ins, setf; ins(path, [(ключ, поле, значення)]) — після src_ru; setf(path, ключ, {поле: значення}) — замінити наявне.
import json, re, sys
def ins(path, items):
    """items: [(key, field, value)] — вставити поле в water-блок запису key (громада чи 'громада/село') після src_ru."""
    s=open(path,encoding='utf-8').read()
    for k,f,u in items:
        m=list(re.finditer(r'\n( +)"'+re.escape(k)+r'": \{(?=\n)', s)); assert len(m)==1,(k,len(m))
        i=m[0].end(); ind=m[0].group(1); end=s.index('\n'+ind+'}', i)
        wm=re.compile(r'\n( +)"water": \{\n').search(s, i-1 if s[i-1]=='\n' else i); assert wm and wm.start()<end, k
        W=wm.group(1); wend=s.index('\n'+W+'}', wm.end())
        sm=re.compile(r'\n( +)"src_ru": ').search(s, wm.end()-1); assert sm and sm.start()<wend, k
        I=sm.group(1); e=s.index('\n', sm.start()+1); line=s[sm.start()+1:e]
        val=json.dumps(u,ensure_ascii=False,indent=1).replace('\n','\n'+I) if isinstance(u,dict) else json.dumps(u,ensure_ascii=False)
        s = s[:e]+'\n'+I+json.dumps(f)+': '+val+','+s[e:] if line.endswith(',') else s[:e]+',\n'+I+json.dumps(f)+': '+val+s[e:]
    d=json.loads(s); open(path,'w',encoding='utf-8').write(s); return d

def setf(path, key, fields):
    """Замінити значення полів у water-блоці запису key (поле має бути в блоці)."""
    s=open(path,encoding='utf-8').read()
    m=list(re.finditer(r'\n( +)"'+re.escape(key)+r'": \{(?=\n)', s)); assert len(m)==1,(key,len(m))
    i=m[0].end(); ind=m[0].group(1); end=s.index('\n'+ind+'}', i)
    wm=re.compile(r'\n( +)"water": \{\n').search(s, i-1 if s[i-1]=='\n' else i); assert wm and wm.start()<end
    W=wm.group(1); a=wm.end(); b=s.index('\n'+W+'}', a)
    blk=s[a:b]
    for f,v in fields.items():
        r=re.compile(r'(\n?\s*)"'+re.escape(f)+r'": (null|true|false|-?[\d.]+|"(?:[^"\\]|\\.)*")')
        mm=list(r.finditer(blk)); assert len(mm)==1,(key,f,len(mm))
        blk=blk[:mm[0].start(2)]+json.dumps(v,ensure_ascii=False)+blk[mm[0].end(2):]
    s=s[:a]+blk+s[b:]; d=json.loads(s); open(path,'w',encoding='utf-8').write(s); return d
