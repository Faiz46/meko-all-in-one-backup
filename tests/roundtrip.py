"""Run only on the disposable local fixtures documented in README."""
import hashlib, requests
from bs4 import BeautifulSoup

key='temporary-test-password'
def login(port):
    base=f'http://127.0.0.1:{port}/wp-admin/'
    session=requests.Session()
    session.get(base+'../wp-login.php')
    session.post(base+'../wp-login.php',data=dict(log='tester',pwd='localtest123'),allow_redirects=False)
    def page():
        return BeautifulSoup(session.get(base+'tools.php?page=client-clone').content,'html.parser')
    nonce=page().select_one('#cc-job')['data-nonce']
    def job(op,**args):
        files={'chunk':args.pop('chunk')} if 'chunk' in args else None
        response=session.post(base+'admin-ajax.php',data=dict(action='cc_job',_ajax_nonce=nonce,op=op,**args),files=files)
        try: return response.json()
        except ValueError: raise RuntimeError(response.text[:400])
    return session,base,page,job

s,base,page,source=login(8201)
assert not source('offset',id='0'*64)['success']
export=source('export',key=key)
assert export['success'],export
form=page().select_one('input[value="'+export['data']+'"]').parent
fields={e['name']:e['value'] for e in form.select('input[name]')}
archive=s.post(base+'admin-post.php',data=fields).content
assert archive.startswith(b'PK')
print('Backup bytes',len(archive))
_,_,_,dest=login(8202)
uid=hashlib.sha256(archive).hexdigest()
for pos in range(0,len(archive),1048576):
    assert dest('offset',id=uid)['data']==pos
    result=dest('chunk',id=uid,offset=pos,chunk=archive[pos:pos+1048576])
    assert result['success'],result
    if not pos:
        assert not dest('chunk',id=uid,offset=0,chunk=b'duplicate')['success']
        _,_,_,dest=login(8202)
def restore(password):
    return dest('restore',id=uid,size=len(archive),key=password,confirm='yes')
assert not restore('wrong-password-123456')['success']
result=restore(key)
print(result)
assert result['success']
assert 'tiny' in requests.get('http://127.0.0.1:8202/').text
assert s.post(base+'admin-post.php',data=dict(fields,delete=''),allow_redirects=False).status_code==302
